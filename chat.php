<?php
@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', '0');
while (ob_get_level() > 0) {
    ob_end_flush();
}
ob_implicit_flush(true);

$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true) ?: [];
$question = trim($input['question'] ?? '');

if (!$question || !file_exists(__DIR__ . '/vectors.json')) {
    header('Content-Type: application/x-ndjson; charset=utf-8');
    echo json_encode([
        'sources' => 'None',
        'token' => 'Please index your documents first.',
        'done' => true
    ]) . "\n";
    exit;
}

function getEmbedding($text) {
    $ch = curl_init('http://localhost:11434/api/embed');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => 'nomic-embed-text',
            'input' => $text
        ])
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);
    if ($raw === false) {
        return [];
    }
    $decoded = json_decode($raw, true);
    return $decoded['embeddings'][0] ?? [];
}

function cosineSimilarity($vecA, $vecB) {
    $dot = 0.0;
    $normA = 0.0;
    $normB = 0.0;
    $len = min(count($vecA), count($vecB));
    for ($i = 0; $i < $len; $i++) {
        $dot += $vecA[$i] * $vecB[$i];
        $normA += $vecA[$i] * $vecA[$i];
        $normB += $vecB[$i] * $vecB[$i];
    }
    return ($normA == 0 || $normB == 0) ? 0 : $dot / (sqrt($normA) * sqrt($normB));
}

// 1. Embed the user's question
$qVector = getEmbedding($question);

// 2. Score all stored chunks and sort highest similarity first
$store = json_decode(file_get_contents(__DIR__ . '/vectors.json'), true) ?: [];
foreach ($store as &$item) {
    $item['score'] = cosineSimilarity($qVector, $item['vector'] ?? []);
}
unset($item);
usort($store, fn($a, $b) => $b['score'] <=> $a['score']);

// 3. Pick top 3 chunks as context
$topChunks = array_slice($store, 0, 3);
$context = "";
$sources = [];
foreach ($topChunks as $chunk) {
    $context .= "---\n" . ($chunk['text'] ?? '') . "\n";
    if (!empty($chunk['source'])) {
        $sources[] = $chunk['source'];
    }
}
$sourceLabel = !empty($sources) ? implode(', ', array_unique($sources)) : 'None';

// Start streaming response headers
header('Content-Type: application/x-ndjson; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Accel-Buffering: no');

// Send matched sources immediately
echo json_encode(['sources' => $sourceLabel]) . "\n";
flush();

// 4. Stream answer from Llama 3.2
$lineBuffer = '';
$ch = curl_init('http://localhost:11434/api/chat');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode([
        'model' => 'llama3.2',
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
    CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$lineBuffer) {
        $lineBuffer .= $data;
        while (($pos = strpos($lineBuffer, "\n")) !== false) {
            $line = trim(substr($lineBuffer, 0, $pos));
            $lineBuffer = substr($lineBuffer, $pos + 1);

            if ($line === '') {
                continue;
            }

            $chunk = json_decode($line, true);
            if (!is_array($chunk)) {
                continue;
            }

            if (!empty($chunk['error'])) {
                echo json_encode(['error' => $chunk['error'], 'done' => true]) . "\n";
                flush();
                continue;
            }

            $token = $chunk['message']['content'] ?? '';
            $isDone = !empty($chunk['done']);

            if ($token !== '' || $isDone) {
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
curl_close($ch);

if ($ok === false || $curlErr !== '') {
    echo json_encode([
        'error' => 'Error contacting Ollama: ' . ($curlErr ?: 'Connection failed'),
        'done' => true
    ]) . "\n";
    flush();
}