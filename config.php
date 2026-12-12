<?php

function getOllamaHost(): string
{
    $host = getenv('OLLAMA_HOST');
    if ($host === false || trim($host) === '') {
        return 'http://localhost:11434';
    }
    return rtrim(trim($host), '/');
}

function getOllamaApiKey(): string
{
    $key = getenv('OLLAMA_API_KEY');
    return ($key === false) ? '' : trim($key);
}

function getEmbedModel(): string
{
    $model = getenv('OLLAMA_EMBED_MODEL');
    return ($model === false || trim($model) === '') ? 'nomic-embed-text' : trim($model);
}

function getChatModel(): string
{
    $model = getenv('OLLAMA_CHAT_MODEL');
    return ($model === false || trim($model) === '') ? 'llama3.2' : trim($model);
}

function getOllamaHeaders(): array
{
    $headers = ['Content-Type: application/json'];
    $apiKey = getOllamaApiKey();
    if ($apiKey !== '') {
        $headers[] = 'Authorization: Bearer ' . $apiKey;
    }
    return $headers;
}
