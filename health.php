<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config.php';

try {
    $storage = getStorageDir();
    echo json_encode([
        'ok' => true,
        'php' => PHP_VERSION,
        'curl' => function_exists('curl_init'),
        'pdf_parser' => class_exists(\Smalot\PdfParser\Parser::class),
        'ollama_host' => getOllamaHost(),
        'api_key_configured' => getOllamaApiKey() !== '',
        'chat_model_configured' => getChatModel() !== '',
        'embedding_model_configured' => getEmbedModel() !== '',
        'storage_writable' => is_writable($storage),
    ], JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
