<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', '0');
while (ob_get_level() > 0) {
    ob_end_flush();
}
ob_implicit_flush(true);

require_once __DIR__ . '/config.php';

header('Content-Type: application/x-ndjson; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Accel-Buffering: no');

function emitLine(array $payload): void
{
    echo json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n";
    flush();
}

function cosineSimilarity(array $a, array $b): float
{
    if (count($a) !== count($b) || $a === [] || $b === []) {
        return 0.0;
    }
    $dot = $normA = $normB = 0.0;
    foreach ($a as $i => $value) {
        $x = (float) $value;
        $y = (float) $b[$i];
        $dot += $x * $y;
        $normA += $x * $x;
        $normB += $y * $y;
    }
    if ($normA <= 0.0 || $normB <= 0.0) {
        return 0.0;
    }
    return $dot / (sqrt($normA) * sqrt($normB));
}

$input = json_decode((string) file_get_contents('php://input'), true) ?: [];
$question = trim((string) ($input['question'] ?? ''));

if ($question === '') {
    emitLine(['error' => 'Please enter a question.', 'done' => true]);
    exit;
}

$configError = getOllamaConfigError();
if ($configError !== null) {
    emitLine(['error' => $configError, 'done' => true]);
    exit;
}

try {
    $vectorsPath = getVectorsPath();
} catch (Throwable $e) {
    emitLine(['error' => $e->getMessage(), 'done' => true]);
    exit;
}

if (!is_file($vectorsPath)) {
    emitLine(['error' => 'No indexed documents found. Upload a document first.', 'done' => true]);
    exit;
}

$queryEmbedding = getEmbedding($question);
if (!$queryEmbedding['ok']) {
    emitLine(['error' => 'Query embedding failed: ' . $queryEmbedding['error'], 'done' => true]);
    exit;
}

$store = json_decode((string) file_get_contents($vectorsPath), true);
if (!is_array($store) || $store === []) {
    emitLine(['error' => 'The vector store is empty. Upload or re-index your documents.', 'done' => true]);
    exit;
}

foreach ($store as &$item) {
    $item['score'] = cosineSimilarity(
        $queryEmbedding['vector'],
        is_array($item['vector'] ?? null) ? $item['vector'] : []
    );
}
unset($item);

usort($store, static fn($left, $right) => ($right['score'] ?? 0.0) <=> ($left['score'] ?? 0.0));
$topChunks = array_slice($store, 0, 4);
$context = '';
$sources = [];

foreach ($topChunks as $chunk) {
    $context .= "\n---\n" . (string) ($chunk['text'] ?? '') . "\n";
    if (!empty($chunk['source'])) {
        $sources[] = (string) $chunk['source'];
    }
}
emitLine(['sources' => $sources ? implode(', ', array_unique($sources)) : 'None']);

$url = getOllamaApiUrl('chat');
$payload = [
    'model' => getChatModel(),
    'stream' => true,
    'messages' => [
        [
            'role' => 'system',
            'content' => 'Answer only using the supplied document context. If the answer is not in the context, say: "I cannot find that in your documents."',
        ],
        [
            'role' => 'user',
            'content' => "Document context:\n{$context}\nQuestion: {$question}",
        ],
    ],
];

$ch = curl_init($url);
$buffer = '';
$finished = false;
$httpStatus = 0;

curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => false,
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT => 180,
    CURLOPT_HTTPHEADER => getOllamaHeaders(),
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    CURLOPT_WRITEFUNCTION => function ($handle, string $data) use (&$buffer, &$finished, &$httpStatus): int {
        $httpStatus = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $buffer .= $data;

        while (($newline = strpos($buffer, "\n")) !== false) {
            $line = trim(substr($buffer, 0, $newline));
            $buffer = substr($buffer, $newline + 1);
            if ($line === '' || $finished) {
                continue;
            }

            $part = json_decode($line, true);
            if (!is_array($part)) {
                $finished = true;
                emitLine(['error' => 'Ollama returned a non-JSON response (HTTP ' . $httpStatus . '). Check the API key, model, and endpoint.', 'done' => true]);
                continue;
            }

            if (!empty($part['error'])) {
                $finished = true;
                emitLine(['error' => (string) $part['error'], 'done' => true]);
                continue;
            }

            $token = (string) ($part['message']['content'] ?? '');
            $done = !empty($part['done']);
            if ($token !== '' || $done) {
                emitLine(['token' => $token, 'done' => $done]);
            }
            if ($done) {
                $finished = true;
            }
        }
        return strlen($data);
    },
]);

$result = curl_exec($ch);
$curlError = curl_error($ch);
$httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if (!$finished) {
    if ($result === false || $curlError !== '') {
        emitLine(['error' => 'Ollama chat request failed: ' . ($curlError ?: 'connection error'), 'done' => true]);
    } elseif ($httpStatus === 401 || $httpStatus === 403) {
        emitLine(['error' => 'Ollama rejected authentication (HTTP ' . $httpStatus . '). Verify OLLAMA_API_KEY in Render.', 'done' => true]);
    } elseif ($httpStatus >= 400) {
        emitLine(['error' => 'Ollama chat endpoint returned HTTP ' . $httpStatus . '. Check OLLAMA_CHAT_MODEL and API access.', 'done' => true]);
    } else {
        emitLine(['token' => '', 'done' => true]);
    }
}
