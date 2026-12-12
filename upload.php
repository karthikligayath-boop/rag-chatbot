<?php
declare(strict_types=1);
ob_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';

function respondJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    if (ob_get_length() !== false) {
        ob_clean();
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $docsDir = getDocsDir();
    $vectorsFile = getVectorsPath();

    if (!isset($_FILES['doc']) || !is_array($_FILES['doc']) ||
        ($_FILES['doc']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        respondJson(['error' => 'Please choose a valid .txt or .pdf file.'], 400);
    }

    $originalName = basename((string) $_FILES['doc']['name']);
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName) ?: 'document';
    $extension = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));

    if (!in_array($extension, ['txt', 'pdf'], true)) {
        respondJson(['error' => 'Only .txt and .pdf files are allowed.'], 400);
    }

    $targetPath = $docsDir . DIRECTORY_SEPARATOR . $safeName;
    if (!move_uploaded_file($_FILES['doc']['tmp_name'], $targetPath)) {
        respondJson(['error' => 'Could not save the uploaded file. Check the Render disk mount and write permissions.'], 500);
    }

    try {
        $content = extractDocumentText($targetPath, $extension);
    } catch (Throwable $e) {
        respondJson(['error' => 'Could not read the document: ' . $e->getMessage()], 500);
    }

    if ($content === '') {
        respondJson(['error' => "No extractable text found in {$safeName}."], 400);
    }

    $existing = [];
    if (is_file($vectorsFile)) {
        $decoded = json_decode((string) file_get_contents($vectorsFile), true);
        if (is_array($decoded)) {
            $existing = array_values(array_filter(
                $decoded,
                static fn($entry) => ($entry['source'] ?? '') !== $safeName
            ));
        }
    }

    $newEntries = [];
    foreach (splitIntoChunks($content) as $chunk) {
        $embedding = getEmbedding($chunk);
        if (!$embedding['ok']) {
            respondJson([
                'error' => 'The file was uploaded, but indexing stopped: ' . $embedding['error'],
                'hint' => 'Check OLLAMA_API_KEY, OLLAMA_HOST, and OLLAMA_EMBED_MODEL in Render.',
            ], 502);
        }
        $newEntries[] = [
            'source' => $safeName,
            'text' => $chunk,
            'vector' => $embedding['vector'],
        ];
    }

    if ($newEntries === []) {
        respondJson(['error' => 'No usable text chunks were created from this document.'], 400);
    }

    $json = json_encode(array_merge($existing, $newEntries), JSON_UNESCAPED_UNICODE);
    if ($json === false || file_put_contents($vectorsFile, $json, LOCK_EX) === false) {
        respondJson(['error' => 'Could not write vectors.json. Check APP_STORAGE_DIR permissions and persistent disk configuration.'], 500);
    }

    respondJson([
        'message' => "Uploaded {$safeName} and indexed " . count($newEntries) . ' chunks.',
        'chunks' => count($newEntries),
    ]);
} catch (Throwable $e) {
    respondJson(['error' => $e->getMessage()], 500);
}
