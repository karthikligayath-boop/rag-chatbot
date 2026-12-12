<?php
declare(strict_types=1);
ob_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';

function respondIngestJson(array $payload, int $status = 200): never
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
    $vectorFile = getVectorsPath();
    $files = glob($docsDir . '/*.{txt,pdf}', GLOB_BRACE) ?: [];

    $vectorStore = [];
    $skipped = [];

    foreach ($files as $file) {
        $filename = basename($file);
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        try {
            $content = extractDocumentText($file, $extension);
        } catch (Throwable $e) {
            $skipped[] = $filename . ' (' . $e->getMessage() . ')';
            continue;
        }

        if ($content === '') {
            $skipped[] = $filename . ' (empty or unreadable)';
            continue;
        }

        foreach (splitIntoChunks($content) as $chunk) {
            $embedding = getEmbedding($chunk);
            if (!$embedding['ok']) {
                respondIngestJson([
                    'error' => 'Re-index failed for ' . $filename . ': ' . $embedding['error'],
                    'hint' => 'Check OLLAMA_API_KEY, OLLAMA_HOST, and OLLAMA_EMBED_MODEL in Render.',
                ], 502);
            }
            $vectorStore[] = [
                'source' => $filename,
                'text' => $chunk,
                'vector' => $embedding['vector'],
            ];
        }
    }

    $json = json_encode($vectorStore, JSON_UNESCAPED_UNICODE);
    if ($json === false || file_put_contents($vectorFile, $json, LOCK_EX) === false) {
        respondIngestJson(['error' => 'Could not write vector store. Check APP_STORAGE_DIR permissions.'], 500);
    }

    $message = 'Indexed ' . count($vectorStore) . ' chunks successfully.';
    if ($skipped !== []) {
        $message .= ' Skipped: ' . implode(', ', $skipped);
    }
    respondIngestJson(['message' => $message, 'chunks' => count($vectorStore)]);
} catch (Throwable $e) {
    respondIngestJson(['error' => $e->getMessage()], 500);
}
