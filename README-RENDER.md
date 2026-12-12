# DocuMind RAG — Render + Ollama API

This version keeps the PHP RAG flow and frontend, but makes API configuration, errors, storage, and the Docker runtime explicit.

## 1. Why the live upload currently fails

The screenshot shows `indexed 0 chunks (unauthorized)`. The application reached the embedding endpoint, but Ollama rejected the request. For direct access to `https://ollama.com/api`, Ollama requires an API key sent as `Authorization: Bearer <key>`.

The key must be configured in Render's environment settings. Do not put it in `index.html`, Git, or a committed `.env` file.

## 2. Push the fixed project to GitHub

1. Replace the existing project files with the files in this folder.
2. Commit and push the changes to the GitHub repository connected to Render.
3. In Render, trigger a deploy of the latest commit.

## 3. Render environment variables

In **Render → your Web Service → Environment**, add:

| Variable | Value |
|---|---|
| `OLLAMA_HOST` | `https://ollama.com` |
| `OLLAMA_API_KEY` | Your Ollama API key (mark as secret if the UI offers that option) |
| `OLLAMA_CHAT_MODEL` | A cloud chat model available to your Ollama account, e.g. `gemma4:31b` |
| `OLLAMA_EMBED_MODEL` | An embedding model that your selected Ollama API endpoint/account supports |
| `APP_STORAGE_DIR` | `/var/data` |

Save the environment variables and redeploy.

**Important about models:** the old local defaults (`llama3.2` and `nomic-embed-text`) are retained for XAMPP/local Ollama compatibility. They are not guaranteed to be available through direct Ollama Cloud inference. Set both model variables to models supported by your Ollama cloud account. The chat example above is from Ollama's direct cloud API documentation. Confirm embedding-model availability for your account before bulk-uploading documents.

If the API still returns `401` or `403`, check that the key was copied completely, is an Ollama API key (not a website password), has not been revoked, and is saved under the exact variable name `OLLAMA_API_KEY`.

## 4. Persistent storage on Render

Render's normal container filesystem is ephemeral. To keep uploaded PDFs/TXT files and the vector index across restarts and deploys:

1. Add a persistent disk to the Render web service.
2. Set its mount path to `/var/data`.
3. Set `APP_STORAGE_DIR=/var/data` in the service environment.
4. Redeploy.

The app stores documents in `/var/data/docs/` and the index in `/var/data/vectors.json`.

Without a persistent disk, uploads may work for the current running instance but can disappear when Render replaces the instance. Persistent disks may depend on your Render plan.

## 5. Local XAMPP setup

For local Ollama, set these environment values in your local PHP/Apache environment (or configure them in your local setup):

```text
OLLAMA_HOST=http://localhost:11434
OLLAMA_EMBED_MODEL=nomic-embed-text
OLLAMA_CHAT_MODEL=llama3.2
```

Run `composer install` in the project folder. Ensure PHP has cURL enabled and Ollama is running with both models available locally.

## 6. Deployment settings

- Runtime: Docker
- Dockerfile path: `./Dockerfile`
- Port: the container exposes port `80`; Render's Docker web service detects it.
- PHP extensions installed: cURL, mbstring, zip.
- PDF parser: installed by Composer.

## 7. Test after deployment

1. Open the Render URL.
2. Upload a small `.txt` file first.
3. Confirm the green status says it indexed one or more chunks.
4. Ask a question whose answer is present in that file.
5. Confirm a source badge appears under the answer.
6. Upload a PDF after the TXT test succeeds.

If upload fails, the UI now shows the actual API error and a hint rather than silently continuing with zero vectors.

## 8. Security

- Never commit your real `OLLAMA_API_KEY`.
- Do not add the API key to frontend JavaScript or HTML.
- Rotate the key if it has ever been committed or shared publicly.
