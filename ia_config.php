<?php
/**
 * ia_config.php
 * ---------------------------------------------------------------------------
 * Configuración central de Ollama. Se cambia UNA sola vez aquí y afecta tanto
 * a api.php (modo normal) como a ia_stream.php (modo streaming/tiempo real).
 *
 * Modelos confirmados en esta máquina con "ollama list":
 *   - llama3.2:1b   -> el más rápido (1.3 GB). Ideal para chat en vivo.
 *   - phi3:latest   -> punto medio (2.2 GB).
 *   - llama3:latest -> el más completo, pero MUCHO más lento en CPU (4.7 GB).
 *
 * Si la IA se siente muy lenta, usa 'llama3.2:1b'. Si quieres respuestas más
 * elaboradas y no te importa esperar más, usa 'llama3:latest'.
 * ---------------------------------------------------------------------------
 */

define('OLLAMA_HOST', 'http://localhost:11434');
define('OLLAMA_URL', OLLAMA_HOST . '/api/chat');
define('OLLAMA_MODEL', 'llama3.2:1b');

// Límite de tokens de la respuesta. Se subió de 130 a 260: con 130 el modelo
// se quedaba cortando respuestas a la mitad de una idea cuando no lograba
// ser tan breve como se le pedía — 260 da margen de sobra sin dejar de ser
// una respuesta corta.
define('OLLAMA_NUM_PREDICT', 260);
