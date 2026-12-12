<?php
@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', '0');
while (ob_get_level() > 0) {
    ob_end_flush();
}
ob_implicit_flush(true);

require_once __DIR__ . '/config.php';

function buildOllamaEndpoint(string $path): string {
    $host = rtrim(getOllamaHost(), '/');
    $cleanPath = '/' . ltrim($path, '/');
    if (str_ends_with($host, '/api') && str_starts_with($cleanPath, '/api/')) {
        $cleanPath = substr($cleanPath, 4);
    }
    return $host . $cleanPath;
}

header('Content-Type: application/x-ndjson; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Accel-Buffering: no');

$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true) ?: [];
$question = trim((string)($input['question'] ?? ''));

$vectorsPath = __DIR__ . '/vectors.json';
if ($question === '' || !file_exists($vectorsPath)) {
    echo json_encode([
        'sources' => 'None',
        'token' => 'Please index your documents first.',
        'done' => true
    ]) . "\n";
    flush();
    exit;
}

function getQueryEmbedding(string $text): array {
    $url = buildOllamaEndpoint('/api/embed');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => getOllamaHeaders(),
        CURLOPT_POSTFIELDS => json_encode([
            'model' => getEmbedModel(),
            'input' => $text
        ])
    ]);
    $raw = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $curlErr !== '') {
        return ['ok' => false, 'error' => 'Embedding request failed: ' . ($curlErr ?: 'Connection error'), 'vector' => []];
    }

    $decoded = json_decode($raw, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $apiErr = $decoded['error'] ?? ("HTTP {$httpCode} from embed endpoint");
        return ['ok' => false, 'error' => $apiErr, 'vector' => []];
    }

    $vec = $decoded['embeddings'][0] ?? ($decoded['embedding'] ?? []);
    if (!is_array($vec) || empty($vec)) {
        return ['ok' => false, 'error' => 'Empty query embedding returned.', 'vector' => []];
    }

    return ['ok' => true, 'error' => '', 'vector' => $vec];
}

function cosineSimilarity(array $vecA, array $vecB): float {
    $dot = 0.0;
    $normA = 0.0;
    $normB = 0.0;
    $len = min(count($vecA), count($vecB));
    for ($i = 0; $i < $len; $i++) {
        $dot += (float)$vecA[$i] * (float)$vecB[$i];
        $normA += (float)$vecA[$i] * (float)$vecA[$i];
        $normB += (float)$vecB[$i] * (float)$vecB[$i];
    }
    if ($normA == 0.0 || $normB == 0.0) {
        return 0.0;
    }
    return $dot / (sqrt($normA) * sqrt($normB));
}

$qEmbed = getQueryEmbedding($question);
if (!$qEmbed['ok']) {
    echo json_encode([
        'sources' => 'None',
        'error' => $qEmbed['error'],
        'done' => true
    ]) . "\n";
    flush();
    exit;
}

$store = json_decode((string)file_get_contents($vectorsPath), true);
if (!is_array($store) || empty($store)) {
    echo json_encode([
        'sources' => 'None',
        'token' => 'No indexed chunks found. Please upload or re-index documents.',
        'done' => true
    ]) . "\n";
    flush();
    exit;
}

foreach ($store as &$item) {
    $item['score'] = cosineSimilarity($qEmbed['vector'], is_array($item['vector'] ?? null) ? $item['vector'] : []);
}
unset($item);

usort($store, static fn($a, $b) => ($b['score'] ?? 0.0) <=> ($a['score'] ?? 0.0));

$topChunks = array_slice($store, 0, 3);
$context = '';
$sources = [];
foreach ($topChunks as $chunk) {
    $context .= "---\n" . ($chunk['text'] ?? '') . "\n";
    if (!empty($chunk['source'])) {
        $sources[] = (string)$chunk['source'];
    }
}
$sourceLabel = !empty($sources) ? implode(', ', array_unique($sources)) : 'None';

echo json_encode(['sources' => $sourceLabel]) . "\n";
flush();

$lineBuffer = '';
$streamFinished = false;
$chatHttpCode = 0;
$url = buildOllamaEndpoint('/api/chat');

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_TIMEOUT => 120,
    CURLOPT_HTTPHEADER => getOllamaHeaders(),
    CURLOPT_POSTFIELDS => json_encode([
        'model' => getChatModel(),
        'stream' => true,
        'messages' => [
            [
                'role' => 'system',
                'content' => 'Answer the user question ONLY using the provided context. If the answer is not in the context, say "I cannot find that in your documents."'
            ],
            [
                'role' => 'user',
                'content' => "Context:\n$context\nQuestion: $question"
            ]
        ]
    ]),
    CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$lineBuffer, &$streamFinished, &$chatHttpCode) {
        $chatHttpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $lineBuffer .= $data;

        while (($pos = strpos($lineBuffer, "\n")) !== false) {
            $line = trim(substr($lineBuffer, 0, $pos));
            $lineBuffer = substr($lineBuffer, $pos + 1);

            if ($line === '' || $streamFinished) {
                continue;
            }

            $chunk = json_decode($line, true);
            if (!is_array($chunk)) {
                if ($chatHttpCode >= 400) {
                    $streamFinished = true;
                    echo json_encode(['error' => "Ollama chat error (HTTP {$chatHttpCode}): {$line}", 'done' => true]) . "\n";
                    flush();
                }
                continue;
            }

            if (!empty($chunk['error'])) {
                $streamFinished = true;
                echo json_encode(['error' => $chunk['error'], 'done' => true]) . "\n";
                flush();
                continue;
            }

            $token = $chunk['message']['content'] ?? '';
            $isDone = !empty($chunk['done']);

            if ($token !== '' || $isDone) {
                if ($isDone) {
                    $streamFinished = true;
                }
                echo json_encode([
                    'token' => $token,
                    'done' => $isDone
                ]) . "\n";
                flush();
            }
        }
        return strlen($data);
    }
]);

$ok = curl_exec($ch);
$curlErr = curl_error($ch);
$chatHttpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($ok === false || $curlErr !== '') {
    if (!$streamFinished) {
        echo json_encode([
            'error' => 'Error contacting LLM service: ' . ($curlErr ?: 'Connection failed'),
            'done' => true
        ]) . "\n";
        flush();
    }
} elseif ($chatHttpCode >= 400 && !$streamFinished) {
    echo json_encode([
        'error' => "Ollama chat endpoint returned HTTP {$chatHttpCode}.",
        'done' => true
    ]) . "\n";
    flush();
} elseif (!$streamFinished) {
    echo json_encode([
        'token' => '',
        'done' => true
    ]) . "\n";
    flush();
}