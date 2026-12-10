# Ollama chatbot setup

The Bella Vista chatbot now uses Ollama by default and keeps Gemini plus its built-in replies as fallbacks.

## Start Ollama locally

1. Install Ollama for Windows from [ollama.com/download](https://ollama.com/download).
2. Open PowerShell and download the configured model:

   ```powershell
   ollama pull llama3.2:3b
   ```

3. Leave the Ollama app/service running. Its local API should respond at `http://127.0.0.1:11434`.
4. Restart Apache in XAMPP after changing Windows environment variables.

The chatbot's Ollama settings can be overridden with server environment variables:

| Variable | Default | Purpose |
| --- | --- | --- |
| `AI_PROVIDER` | `ollama` | Set to `gemini` to prefer Gemini instead. |
| `OLLAMA_BASE_URL` | `http://127.0.0.1:11434` | Ollama server address reachable by PHP/Apache. |
| `OLLAMA_MODEL` | `llama3.2:3b` | A model already pulled into Ollama. |

If Ollama cannot be reached or the selected model is missing, the chatbot tries Gemini when `GEMINI_API_KEY` is configured, then uses its built-in restaurant responses. Ollama's local chat API uses `POST /api/chat` and accepts non-streaming requests; see the [official Ollama API documentation](https://docs.ollama.com/api/chat).
