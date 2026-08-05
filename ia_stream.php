<?php
/**
 * ia_stream.php
 * ---------------------------------------------------------------------------
 * Endpoint dedicado para conversación EN VIVO con la IA: en vez de esperar a
 * que Ollama termine toda la respuesta y mandar un solo bloque de texto (lo
 * que hacía sentir el asistente "lento" aunque estuviera trabajando bien),
 * este endpoint reenvía cada pedazo de texto al navegador apenas Ollama lo
 * genera — igual que la animación de "escribiendo" que ves en Claude.
 *
 * Formato de salida: Server-Sent Events simplificado.
 * Cada evento: "data: {"delta":"texto parcial"}\n\n"
 * Evento final: "data: [DONE]\n\n"
 * ---------------------------------------------------------------------------
 */

// Sin límite de tiempo: una respuesta larga en un modelo local puede tardar
// más que el max_execution_time por defecto de PHP (30s), y eso es lo que
// antes cortaba la conexión a medias y mostraba "no pude conectarme".
set_time_limit(0);
ini_set('max_execution_time', '0');

require_once 'conexion.php';
require_once 'ia_config.php';
require_once 'ia_contexto.php';

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache');
header('Connection: keep-alive');
header('X-Accel-Buffering: no'); // por si en el futuro corre detrás de nginx
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

// Apaga cualquier buffer de salida (Apache/PHP a veces guardan la salida en
// vez de enviarla al instante) para que el flush() de abajo sí sea inmediato.
while (ob_get_level() > 0) {
    ob_end_flush();
}

function enviarEvento(string $json): void
{
    echo 'data: ' . $json . "\n\n";
    if (ob_get_level() > 0) {
        @ob_flush();
    }
    @flush();
}

if (!isset($conexion)) {
    enviarEvento(json_encode(['error' => 'Error de conexion a la base de datos'], JSON_UNESCAPED_UNICODE));
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
$mensaje = trim((string) ($body['mensaje'] ?? ''));
$historial = is_array($body['historial'] ?? null) ? $body['historial'] : [];
$modo = trim((string) ($body['modo'] ?? '')); // '' = asistente de compras normal, 'bienestar' = consulta guiada
$paciente = is_array($body['paciente'] ?? null) ? $body['paciente'] : [];

if ($mensaje === '') {
    enviarEvento(json_encode(['error' => 'Se requiere el mensaje'], JSON_UNESCAPED_UNICODE));
    exit;
}

$systemPrompt = $modo === 'bienestar'
    ? construirSystemPromptBienestar($conexion, $paciente)
    : construirSystemPromptSalud($conexion);
$mensajes = construirMensajesOllama($systemPrompt, $historial, $mensaje);

// Buffer para reensamblar líneas: Ollama manda un objeto JSON completo por
// línea (NDJSON), pero curl puede entregarlo cortado en pedazos arbitrarios,
// así que se van acumulando bytes hasta tener una línea completa ("\n").
$buffer = '';

$ch = curl_init(OLLAMA_URL);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode([
        'model' => OLLAMA_MODEL,
        'messages' => $mensajes,
        'stream' => true,
        'options' => ['num_predict' => OLLAMA_NUM_PREDICT],
    ], JSON_UNESCAPED_UNICODE),
    CURLOPT_TIMEOUT => 0, // sin límite: el stream puede tardar, pero va mandando texto igual
    CURLOPT_WRITEFUNCTION => function ($curlHandle, $chunk) use (&$buffer) {
        $buffer .= $chunk;
        while (($posSalto = strpos($buffer, "\n")) !== false) {
            $linea = trim(substr($buffer, 0, $posSalto));
            $buffer = substr($buffer, $posSalto + 1);
            if ($linea === '') {
                continue;
            }
            $obj = json_decode($linea, true);
            if (!is_array($obj)) {
                continue;
            }
            $delta = $obj['message']['content'] ?? '';
            if ($delta !== '') {
                enviarEvento(json_encode(['delta' => $delta], JSON_UNESCAPED_UNICODE));
            }
            if (!empty($obj['done'])) {
                enviarEvento('[DONE]');
            }
        }
        return strlen($chunk); // curl exige devolver cuántos bytes se consumieron
    },
]);

$ok = curl_exec($ch);
$errorCurl = curl_error($ch);
curl_close($ch);

if ($ok === false) {
    enviarEvento(json_encode([
        'error' => 'No se pudo conectar con Ollama en ' . OLLAMA_URL . '. Verifica que esté corriendo y que el modelo "' . OLLAMA_MODEL . '" esté descargado. Detalle: ' . $errorCurl
    ], JSON_UNESCAPED_UNICODE));
}
