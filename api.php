<?php
// Buffer de salida: si algo (warnings, notices, BOM, espacios) se imprime antes
// de tiempo, lo descartamos en responder() para que la respuesta SIEMPRE sea
// JSON puro. Esto es lo que suele causar "Unexpected token '<'..." en el navegador.
ob_start();
ini_set('display_errors', '0'); // no mostrar warnings/notices como HTML
error_reporting(E_ALL);         // pero sí seguimos registrándolos en el log del servidor
set_time_limit(0);              // sin límite de tiempo — Ollama en CPU puede tardar más que los 30s por defecto de PHP
 
// Si ocurre un error fatal (parse error, typeerror, etc.) que mate el script
// antes de llegar a responder(), igual devolvemos JSON válido en vez de la
// página de error HTML por defecto de PHP.
register_shutdown_function(function () {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (ob_get_length() !== false) {
            ob_clean();
        }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'status' => 'error',
            'message' => 'Error interno del servidor',
            'data' => new stdClass()
        ], JSON_UNESCAPED_UNICODE);
    }
});
 
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
header("Content-Type: application/json; charset=utf-8");
 
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}
 
require_once 'conexion.php';
require_once 'ia_config.php';
require_once 'ia_contexto.php';

/**
 * Llama al modelo de Ollama que corre en esta misma máquina (o en la red
 * local) para generar una respuesta conversacional real, dando como contexto
 * el catálogo de productos y las condiciones de salud REALES de la base de
 * datos, para que el modelo no invente productos que no existen.
 *
 * NOTA: esta es la variante "sin streaming" (espera la respuesta completa).
 * El asistente del sitio usa ia_stream.php (respuesta en vivo, más rápida de
 * sentir); esta función queda como respaldo/uso directo desde otras partes.
 *
 * $historial es un arreglo de turnos previos [{rol:'user'|'asistente', texto:'...'}],
 * enviado por el frontend para que la IA recuerde el hilo de la conversación.
 */
function llamarOllama(PDO $conexion, string $mensaje, array $historial): string
{
    $systemPrompt = construirSystemPromptSalud($conexion);
    $mensajes = construirMensajesOllama($systemPrompt, $historial, $mensaje);

    $ch = curl_init(OLLAMA_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => OLLAMA_MODEL,
            'messages' => $mensajes,
            'stream' => false,
            'options' => ['num_predict' => OLLAMA_NUM_PREDICT],
        ], JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => 0, // sin límite (algunos modelos locales tardan bastante)
    ]);
    $respuestaCruda = curl_exec($ch);
    $errorCurl = curl_error($ch);
    $codigoHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($respuestaCruda === false || $errorCurl !== '') {
        throw new RuntimeException('No se pudo conectar con Ollama en ' . OLLAMA_URL . '. Verifica que esté corriendo ("ollama serve") — detalle: ' . $errorCurl);
    }
    if ($codigoHttp !== 200) {
        throw new RuntimeException('Ollama respondió con código ' . $codigoHttp . '. Verifica que el modelo "' . OLLAMA_MODEL . '" esté descargado ("ollama pull ' . OLLAMA_MODEL . '").');
    }

    $json = json_decode($respuestaCruda, true);
    $texto = trim((string) ($json['message']['content'] ?? ''));
    if ($texto === '') {
        throw new RuntimeException('Ollama respondió vacío. Intenta de nuevo.');
    }

    return $texto;
}

 
/**
 * Respuesta unica para TODA la API.
 * Siempre: { "status": "success"|"error", "message": "...", "data": {...|[...]} }
 * $data acepta array asociativo, array indexado o null (se convierte en objeto vacio).
 */
function responder(string $status, string $message, $data = null): void
{
    if ($data === null) {
        $data = new stdClass(); // {} en JSON en vez de null
    }
    if (ob_get_length() !== false) {
        ob_clean(); // descarta cualquier salida accidental (warnings, BOM, espacios) antes del JSON
    }
    echo json_encode([
        'status'  => $status,
        'message' => $message,
        'data'    => $data
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
 
if (!isset($conexion)) {
    responder('error', 'Error de conexion a la base de datos');
}
 
/**
 * Extraccion de la accion y el payload, soportando dos estilos de llamada:
 *  1) GET  api.php?accion=listar_productos            -> payload = $_GET
 *  2) POST api.php?accion=facturar  (body = datos)     -> payload = body JSON
 *     POST api.php (body = {accion, datos})            -> payload = datos
 */
$metodo = $_SERVER['REQUEST_METHOD'];
$accion = $_GET['accion'] ?? null;
$payload = [];
 
if ($metodo === 'GET') {
    $payload = $_GET;
} else {
    $json = file_get_contents('php://input');
    $body = json_decode($json, true);
 
    if (!is_array($body)) {
        $body = [];
    }
 
    if ($accion === null) {
        $accion = $body['accion'] ?? null;
    }
 
    $payload = $body['datos'] ?? $body;
}
 
if (!$accion) {
    responder('error', 'Datos invalidos: se requiere la accion');
}
 
try {
    switch ($accion) {
 
        case 'guardar_producto':
            $nombre = trim($payload['nombre'] ?? '');
            $precio = (float) ($payload['precio'] ?? 0);
            $pasillo = (int) ($payload['pasillo'] ?? 1);
            $codigo_barra = trim($payload['codigo_barra'] ?? $payload['codigo'] ?? '');
 
            if ($nombre === '') {
                responder('error', 'El nombre del producto es obligatorio');
            }
 
            $foto_url = trim($payload['foto_url'] ?? $payload['img'] ?? '');
            $descripcion = trim($payload['descripcion'] ?? $payload['desc'] ?? '');
            $exento = !empty($payload['exento']) ? 1 : 0;

            // El formulario de Admin no pide código de barra. Si se deja vacío y la
            // columna codigo_barra es UNIQUE en la tabla, el primer producto nuevo se
            // guarda bien pero el segundo choca contra la misma cadena vacía y el
            // INSERT falla en silencio (parece que "no guarda nada nuevo"). Se genera
            // un código único automático cuando no se proporciona uno.
            if ($codigo_barra === '') {
                $codigo_barra = 'AUTO-' . time() . '-' . random_int(1000, 9999);
            }
 
            $categoria_id = null;
            if (!empty($payload['categoria_id'])) {
                $categoria_id = (int) $payload['categoria_id'];
            } elseif (!empty($payload['categoria'])) {
                $stmt = $conexion->prepare("SELECT id FROM categorias WHERE nombre = :nombre LIMIT 1");
                $stmt->execute([':nombre' => $payload['categoria']]);
                $cat = $stmt->fetch(PDO::FETCH_ASSOC);
 
                if ($cat) {
                    $categoria_id = (int) $cat['id'];
                } else {
                    $stmt = $conexion->prepare("INSERT INTO categorias (nombre) VALUES (:nombre)");
                    $stmt->execute([':nombre' => $payload['categoria']]);
                    $categoria_id = (int) $conexion->lastInsertId();
                }
            } else {
                $categoria_id = 1;
            }
 
            $stmt = $conexion->prepare(
                "INSERT INTO productos (codigo_barra, nombre, precio, categoria_id, pasillo, foto_url, descripcion, exento)
                 VALUES (:codigo_barra, :nombre, :precio, :categoria_id, :pasillo, :foto_url, :descripcion, :exento)"
            );
            $stmt->execute([
                ':codigo_barra' => $codigo_barra,
                ':nombre' => $nombre,
                ':precio' => $precio,
                ':categoria_id' => $categoria_id,
                ':pasillo' => $pasillo,
                ':foto_url' => $foto_url,
                ':descripcion' => $descripcion,
                ':exento' => $exento
            ]);
 
            $id = (int) $conexion->lastInsertId();
            responder('success', 'Producto guardado con ID: ' . $id, ['id' => $id]);
            break;
 
        case 'listar_limpieza':
            $stmt = $conexion->prepare(
                "SELECT id, pasillo, descripcion, estado, fecha FROM limpieza ORDER BY id DESC"
            );
            $stmt->execute();
            $limpieza = $stmt->fetchAll(PDO::FETCH_ASSOC);
            responder('success', 'Alertas de limpieza listadas correctamente', ['limpieza' => $limpieza]);
            break;

        case 'actualizar_limpieza':
            $id = (int) ($payload['id'] ?? 0);
            $estado = trim($payload['estado'] ?? '');
            if ($id <= 0 || $estado === '') {
                responder('error', 'Datos invalidos: se requiere id y estado');
            }
            $stmt = $conexion->prepare("UPDATE limpieza SET estado = :estado WHERE id = :id");
            $stmt->execute([':estado' => $estado, ':id' => $id]);
            responder('success', 'Estado de limpieza actualizado correctamente', ['id' => $id, 'estado' => $estado]);
            break;

        case 'guardar_limpieza':
            $pasillo = (int) ($payload['pasillo'] ?? 0);
            $descripcion = trim($payload['descripcion'] ?? $payload['desc'] ?? '');
            $estado = trim($payload['estado'] ?? 'Activa');
            $fecha = $payload['fecha'] ?? $payload['timestamp'] ?? date('Y-m-d H:i:s');
 
            if ($pasillo <= 0) {
                responder('error', 'El pasillo es obligatorio');
            }
 
            $stmt = $conexion->prepare(
                "INSERT INTO limpieza (pasillo, descripcion, estado, fecha)
                 VALUES (:pasillo, :descripcion, :estado, :fecha)"
            );
            $stmt->execute([
                ':pasillo' => $pasillo,
                ':descripcion' => $descripcion,
                ':estado' => $estado,
                ':fecha' => $fecha
            ]);
 
            $id = (int) $conexion->lastInsertId();
            responder('success', 'Alerta de limpieza guardada con ID: ' . $id, ['id' => $id]);
            break;


        case 'facturar':
            $nombre_cliente = trim($payload['cliente'] ?? $payload['nombre_cliente'] ?? 'Cliente Desconocido');
            $rtn_dni = trim($payload['documento'] ?? $payload['rtn_dni'] ?? '');
            $email = trim($payload['correo'] ?? $payload['email'] ?? '');
            $metodo_pago = trim($payload['metodo'] ?? $payload['metodo_pago'] ?? 'Efectivo');
            $subtotal = (float) ($payload['subtotal'] ?? 0);
            $isv = (float) ($payload['isv'] ?? 0);
            $total = (float) ($payload['total'] ?? ($subtotal + $isv));
 
            if ($total >= 800) {
                $total = round($total * 0.90, 2);
            }
 
            $fecha = $payload['fecha'] ?? date('Y-m-d H:i:s');
            $items = $payload['items'] ?? $payload['productos'] ?? [];
            $datos_items = json_encode($items, JSON_UNESCAPED_UNICODE);
 
            $stmt = $conexion->prepare(
                "INSERT INTO facturas (nombre_cliente, rtn_dni, email, metodo_pago, subtotal, isv, total, fecha, datos_items)
                 VALUES (:nombre_cliente, :rtn_dni, :email, :metodo_pago, :subtotal, :isv, :total, :fecha, :datos_items)"
            );
            $stmt->execute([
                ':nombre_cliente' => $nombre_cliente,
                ':rtn_dni' => $rtn_dni,
                ':email' => $email,
                ':metodo_pago' => $metodo_pago,
                ':subtotal' => $subtotal,
                ':isv' => $isv,
                ':total' => $total,
                ':fecha' => $fecha,
                ':datos_items' => $datos_items
            ]);
 
            $id = (int) $conexion->lastInsertId();
            // Puntos del programa de fidelización "Despensa+": L.10 gastados = 1 punto.
            $puntos = (int) floor($total / 10);
            responder('success', 'Factura guardada con ID: ' . $id, [
                'id' => $id,
                'total' => $total,
                'subtotal' => $subtotal,
                'isv' => $isv,
                'fecha' => $fecha,
                'puntos' => $puntos
            ]);
            break;
 
        case 'eliminar_producto':
            $id = (int) ($payload['id'] ?? 0);
            if ($id <= 0) {
                responder('error', 'ID de producto invalido');
            }
            $stmt = $conexion->prepare("DELETE FROM productos WHERE id = :id");
            $stmt->execute([':id' => $id]);
            responder('success', 'Producto eliminado correctamente', ['id' => $id]);
            break;
 
        case 'actualizar_producto':
            $id = (int) ($payload['id'] ?? 0);
            if ($id <= 0) {
                responder('error', 'ID de producto invalido');
            }
            $foto_url = trim($payload['foto_url'] ?? $payload['img'] ?? '');
            $descripcion = trim($payload['descripcion'] ?? $payload['desc'] ?? '');
            $exento = !empty($payload['exento']) ? 1 : 0;

            $categoria_id = null;
            if (!empty($payload['categoria_id'])) {
                $categoria_id = (int) $payload['categoria_id'];
            } elseif (!empty($payload['categoria'])) {
                $stmt = $conexion->prepare("SELECT id FROM categorias WHERE nombre = :nombre LIMIT 1");
                $stmt->execute([':nombre' => $payload['categoria']]);
                $cat = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($cat) {
                    $categoria_id = (int) $cat['id'];
                } else {
                    $stmt = $conexion->prepare("INSERT INTO categorias (nombre) VALUES (:nombre)");
                    $stmt->execute([':nombre' => $payload['categoria']]);
                    $categoria_id = (int) $conexion->lastInsertId();
                }
            }

            $sql = "UPDATE productos
                    SET nombre = :nombre, precio = :precio, pasillo = :pasillo, foto_url = :foto_url,
                        descripcion = :descripcion, exento = :exento" . ($categoria_id !== null ? ", categoria_id = :categoria_id" : "") . "
                    WHERE id = :id";
            $stmt = $conexion->prepare($sql);
            $params = [
                ':nombre' => trim($payload['nombre'] ?? ''),
                ':precio' => (float) ($payload['precio'] ?? 0),
                ':pasillo' => (int) ($payload['pasillo'] ?? 1),
                ':foto_url' => $foto_url,
                ':descripcion' => $descripcion,
                ':exento' => $exento,
                ':id' => $id
            ];
            if ($categoria_id !== null) {
                $params[':categoria_id'] = $categoria_id;
            }
            $stmt->execute($params);
            responder('success', 'Producto actualizado correctamente', ['id' => $id]);
            break;
 
        case 'listar_productos':
            $stmt = $conexion->prepare(
                "SELECT p.id, p.codigo_barra, p.nombre, p.precio, p.pasillo, p.foto_url,
                        p.descripcion, p.exento,
                        p.categoria_id, c.nombre AS categoria
                 FROM productos p
                 LEFT JOIN categorias c ON c.id = p.categoria_id
                 ORDER BY p.id DESC"
            );
            $stmt->execute();
            $productos = $stmt->fetchAll(PDO::FETCH_ASSOC);
            responder('success', 'Productos listados correctamente', ['productos' => $productos]);
            break;
 
        case 'productos_mas_vendidos':
            // Recorre todas las facturas, decodifica sus items (datos_items) y
            // suma la cantidad vendida por producto (productoId) para poder
            // armar un carrusel real de "Lo Más Vendido" en el catálogo.
            $stmt = $conexion->prepare("SELECT datos_items FROM facturas");
            $stmt->execute();
            $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $conteo = []; // producto_id => cantidad total vendida

            foreach ($filas as $fila) {
                $items = json_decode($fila['datos_items'] ?? '', true);
                if (!is_array($items)) {
                    continue;
                }
                foreach ($items as $item) {
                    $pid = (int) ($item['productoId'] ?? $item['id'] ?? 0);
                    $cant = (float) ($item['cantidad'] ?? 1);
                    if ($pid <= 0) {
                        continue;
                    }
                    $conteo[$pid] = ($conteo[$pid] ?? 0) + $cant;
                }
            }

            arsort($conteo); // mayor a menor cantidad vendida
            $topIds = array_slice(array_keys($conteo), 0, 12, true);

            $masVendidos = [];
            foreach ($topIds as $pid) {
                $masVendidos[] = [
                    'producto_id' => $pid,
                    'cantidad_vendida' => $conteo[$pid]
                ];
            }

            responder('success', 'Productos mas vendidos obtenidos correctamente', [
                'mas_vendidos' => $masVendidos
            ]);
            break;

        case 'obtener_estadisticas':
            $stmtHoy = $conexion->prepare(
                "SELECT COALESCE(SUM(total), 0) AS total FROM facturas WHERE DATE(fecha) = CURDATE()"
            );
            $stmtHoy->execute();
            $ventasHoy = (float) $stmtHoy->fetch(PDO::FETCH_ASSOC)['total'];
 
            $stmtMes = $conexion->prepare(
                "SELECT COALESCE(SUM(total), 0) AS total FROM facturas
                 WHERE YEAR(fecha) = YEAR(CURDATE()) AND MONTH(fecha) = MONTH(CURDATE())"
            );
            $stmtMes->execute();
            $ventasMes = (float) $stmtMes->fetch(PDO::FETCH_ASSOC)['total'];
 
            $stmtCount = $conexion->prepare(
                "SELECT COUNT(*) AS total FROM facturas WHERE DATE(fecha) = CURDATE()"
            );
            $stmtCount->execute();
            $facturasHoy = (int) $stmtCount->fetch(PDO::FETCH_ASSOC)['total'];
 
            responder('success', 'Estadisticas obtenidas correctamente', [
                'ventas_hoy' => $ventasHoy,
                'ventas_mes' => $ventasMes,
                'facturas_hoy' => $facturasHoy
            ]);
            break;
 
        case 'productos_por_condicion':
            // Usada por el Asistente Virtual: recibe lo que escribió/dijo el
            // cliente (o directamente el nombre de la condición), detecta a
            // qué condición de salud se refiere buscando dentro de
            // restricciones_salud.palabras_clave, y devuelve los productos
            // del inventario REAL etiquetados como aptos ("recomendado")
            // para esa condición.
            $mensaje = trim($payload['mensaje'] ?? $payload['condicion'] ?? '');
            if ($mensaje === '') {
                responder('error', 'Se requiere el mensaje o la condicion de salud');
            }

            // Normaliza a minúsculas y sin tildes para que "diabético",
            // "Diabetes" y "diabetes" empaten igual contra palabras_clave.
            $texto = mb_strtolower($mensaje, 'UTF-8');
            $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);

            $stmtR = $conexion->prepare(
                "SELECT id, nombre_condicion, descripcion, palabras_clave FROM restricciones_salud"
            );
            $stmtR->execute();
            $restricciones = $stmtR->fetchAll(PDO::FETCH_ASSOC);

            $condicion = null;
            foreach ($restricciones as $r) {
                foreach (explode(',', $r['palabras_clave']) as $clave) {
                    $clave = trim($clave);
                    if ($clave !== '' && strpos($texto, $clave) !== false) {
                        $condicion = $r;
                        break 2;
                    }
                }
            }

            // No se reconoció ninguna condición: se responde 'success' igual
            // (no es un error de sistema), con condicion=null para que el
            // asistente pida más detalle en vez de mostrar un error.
            if ($condicion === null) {
                responder('success', 'No se detecto ninguna condicion de salud conocida', [
                    'condicion' => null,
                    'descripcion' => null,
                    'productos' => []
                ]);
            }

            $stmtP = $conexion->prepare(
                "SELECT p.id, p.nombre, p.precio, p.foto_url, p.descripcion, p.pasillo, p.exento,
                        c.nombre AS categoria
                 FROM producto_restriccion pr
                 INNER JOIN productos p  ON p.id = pr.producto_id
                 LEFT JOIN  categorias c ON c.id = p.categoria_id
                 WHERE pr.restriccion_id = :rid
                   AND pr.tipo_relacion = 'recomendado'
                 ORDER BY p.nombre ASC
                 LIMIT 8"
            );
            $stmtP->execute([':rid' => $condicion['id']]);
            $productos = $stmtP->fetchAll(PDO::FETCH_ASSOC);

            responder('success', 'Productos recomendados obtenidos correctamente', [
                'condicion' => $condicion['nombre_condicion'],
                'descripcion' => $condicion['descripcion'],
                'productos' => $productos
            ]);
            break;

        case 'ia_chat':
            // Conversación libre con IA real (Ollama, corre local, sin API key).
            // El frontend manda el mensaje actual + un historial corto para
            // que la IA recuerde el hilo de la conversación.
            $mensajeIA = trim((string) ($payload['mensaje'] ?? ''));
            if ($mensajeIA === '') {
                responder('error', 'Se requiere el mensaje');
            }
            $historialIA = is_array($payload['historial'] ?? null) ? $payload['historial'] : [];

            try {
                $respuestaIA = llamarOllama($conexion, $mensajeIA, $historialIA);
            } catch (RuntimeException $e) {
                // Ollama no está corriendo, el modelo no está descargado, etc.
                // Se responde 'error' con un mensaje claro para depurar, en vez
                // de tumbar el asistente con un JSON roto.
                responder('error', $e->getMessage());
            }

            responder('success', 'Respuesta generada', [
                'respuesta_texto' => $respuestaIA
            ]);
            break;

        case 'ia_armar_carrito':
            // El cliente le pide al asistente que le arme un carrito completo
            // (ej. "armame un carrito de 5 productos para mi diabetes"). Se le
            // pide a la IA que responda SOLO con JSON (nombres exactos del
            // inventario), y luego aquí se buscan esos productos de verdad en
            // la base de datos para devolver sus IDs reales y poder agregarlos
            // al carrito desde el frontend.
            $mensajeCarrito = trim((string) ($payload['mensaje'] ?? ''));
            $cantidadPedida = max(1, min(15, (int) ($payload['cantidad'] ?? 5)));
            if ($mensajeCarrito === '') {
                responder('error', 'Se requiere el mensaje');
            }

            $systemPromptCarrito = construirSystemPromptSalud($conexion)
                . "\n\nTAREA ESPECIAL: el cliente pidió que le armes un carrito de compras. "
                . "Elige exactamente {$cantidadPedida} productos (o menos si el inventario no "
                . "alcanza) de la lista de INVENTARIO REAL de arriba, que sean BENEFICIOSOS o "
                . "SEGUROS para su situación — nunca productos que puedan perjudicarle. "
                . "Responde ÚNICAMENTE con un JSON válido, sin texto antes ni después, sin "
                . "explicación, con este formato exacto: "
                . '{"productos": ["Nombre exacto 1", "Nombre exacto 2"]} '
                . "Usa los nombres EXACTOS tal como aparecen en el inventario.";

            $ch = curl_init(OLLAMA_URL);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode([
                    'model' => OLLAMA_MODEL,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPromptCarrito],
                        ['role' => 'user', 'content' => $mensajeCarrito],
                    ],
                    'stream' => false,
                    'format' => 'json', // Ollama fuerza salida JSON válida con esto
                    'options' => ['temperature' => 0.2, 'num_predict' => 300],
                ], JSON_UNESCAPED_UNICODE),
                CURLOPT_TIMEOUT => 0,
            ]);
            $crudo = curl_exec($ch);
            $errorCurl = curl_error($ch);
            curl_close($ch);

            if ($crudo === false || $errorCurl !== '') {
                responder('error', 'No se pudo conectar con Ollama: ' . $errorCurl);
            }

            $respuestaOllama = json_decode($crudo, true);
            $contenido = trim((string) ($respuestaOllama['message']['content'] ?? ''));
            // Por si el modelo igual agrega ```json ... ``` alrededor del JSON.
            $contenido = preg_replace('/^```json|```$/m', '', $contenido);
            $listaIA = json_decode(trim($contenido), true);
            $nombresIA = is_array($listaIA['productos'] ?? null) ? $listaIA['productos'] : [];

            $productosEncontrados = [];
            foreach ($nombresIA as $nombre) {
                $nombre = trim((string) $nombre);
                if ($nombre === '') {
                    continue;
                }
                // Coincidencia exacta primero; si no, aproximada (LIKE) por si
                // la IA varió mayúsculas/acentos al copiar el nombre.
                $stmtBuscar = $conexion->prepare(
                    "SELECT id, nombre, precio, pasillo, exento
                     FROM productos WHERE nombre = :exacto LIMIT 1"
                );
                $stmtBuscar->execute([':exacto' => $nombre]);
                $fila = $stmtBuscar->fetch(PDO::FETCH_ASSOC);

                if (!$fila) {
                    $stmtBuscar = $conexion->prepare(
                        "SELECT id, nombre, precio, pasillo, exento
                         FROM productos WHERE nombre LIKE :aprox LIMIT 1"
                    );
                    $stmtBuscar->execute([':aprox' => '%' . $nombre . '%']);
                    $fila = $stmtBuscar->fetch(PDO::FETCH_ASSOC);
                }

                if ($fila && !in_array($fila['id'], array_column($productosEncontrados, 'id'), true)) {
                    $productosEncontrados[] = $fila;
                }
            }

            responder('success', 'Carrito sugerido generado', [
                'productos' => $productosEncontrados
            ]);
            break;

        case 'ia_ficha_bienestar':
            // Al terminar la consulta guiada, se le pide a la IA que resuma
            // todo lo hablado en una Ficha de Recomendaciones (NO es una
            // receta médica): productos que puede consumir, productos a
            // evitar, y un resumen breve en texto natural.
            $historialFicha = is_array($payload['historial'] ?? null) ? $payload['historial'] : [];
            $pacienteFicha = is_array($payload['paciente'] ?? null) ? $payload['paciente'] : [];
            if (empty($historialFicha)) {
                responder('error', 'Se requiere el historial de la consulta');
            }

            $transcripcion = '';
            foreach (array_slice($historialFicha, -16) as $turno) {
                $rol = ($turno['rol'] ?? '') === 'asistente' ? 'Asistente' : 'Cliente';
                $texto = trim((string) ($turno['texto'] ?? ''));
                if ($texto !== '') {
                    $transcripcion .= $rol . ': ' . $texto . "\n";
                }
            }

            $systemPromptFicha = construirSystemPromptBienestar($conexion, $pacienteFicha)
                . "\n\nTAREA ESPECIAL: la consulta terminó. Con base en TODO lo conversado abajo, "
                . "genera la Ficha de Recomendaciones final. Responde ÚNICAMENTE con JSON válido, "
                . "sin texto antes ni después, con este formato exacto:\n"
                . '{"resumen": "2-3 oraciones resumiendo la conversación y orientación general", '
                . '"productos_recomendados": ["Nombre exacto 1", "Nombre exacto 2"], '
                . '"productos_evitar": ["Nombre exacto 3"]}' . "\n"
                . "Usa SOLO nombres exactos del INVENTARIO REAL de arriba. No inventes productos. "
                . "No menciones medicamentos. No repitas las reglas de seguridad en el JSON.\n\n"
                . "TRANSCRIPCIÓN DE LA CONSULTA:\n" . $transcripcion;

            $ch = curl_init(OLLAMA_URL);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode([
                    'model' => OLLAMA_MODEL,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPromptFicha],
                        ['role' => 'user', 'content' => 'Genera la ficha final.'],
                    ],
                    'stream' => false,
                    'format' => 'json',
                    'options' => ['temperature' => 0.2, 'num_predict' => 350],
                ], JSON_UNESCAPED_UNICODE),
                CURLOPT_TIMEOUT => 0,
            ]);
            $crudoFicha = curl_exec($ch);
            $errorCurlFicha = curl_error($ch);
            curl_close($ch);

            if ($crudoFicha === false || $errorCurlFicha !== '') {
                responder('error', 'No se pudo conectar con Ollama: ' . $errorCurlFicha);
            }

            $respFicha = json_decode($crudoFicha, true);
            $contenidoFicha = trim((string) ($respFicha['message']['content'] ?? ''));
            $contenidoFicha = preg_replace('/^```json|```$/m', '', $contenidoFicha);
            $ficha = json_decode(trim($contenidoFicha), true);

            $resumen = trim((string) ($ficha['resumen'] ?? ''));
            $nombresRecomendados = is_array($ficha['productos_recomendados'] ?? null) ? $ficha['productos_recomendados'] : [];
            $nombresEvitar = is_array($ficha['productos_evitar'] ?? null) ? $ficha['productos_evitar'] : [];

            // Reutiliza la misma búsqueda exacta -> aproximada del carrito
            // automático, para devolver productos reales con su ID/precio.
            $buscarProductoPorNombre = function (string $nombre) use ($conexion) {
                $nombre = trim($nombre);
                if ($nombre === '') {
                    return null;
                }
                $stmt = $conexion->prepare("SELECT id, nombre, precio, pasillo FROM productos WHERE nombre = :n LIMIT 1");
                $stmt->execute([':n' => $nombre]);
                $fila = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$fila) {
                    $stmt = $conexion->prepare("SELECT id, nombre, precio, pasillo FROM productos WHERE nombre LIKE :n LIMIT 1");
                    $stmt->execute([':n' => '%' . $nombre . '%']);
                    $fila = $stmt->fetch(PDO::FETCH_ASSOC);
                }
                return $fila ?: null;
            };

            $productosRecomendados = array_values(array_filter(array_map($buscarProductoPorNombre, $nombresRecomendados)));
            $productosEvitar = array_values(array_filter(array_map($buscarProductoPorNombre, $nombresEvitar)));

            responder('success', 'Ficha generada correctamente', [
                'resumen' => $resumen,
                'productos_recomendados' => $productosRecomendados,
                'productos_evitar' => $productosEvitar
            ]);
            break;

        case 'guardar_consulta_bienestar':
            // Guarda el registro de la consulta (datos de admisión + lo que
            // se conversó + la ficha final) en la base de datos.
            $nombreCliente = trim($payload['nombre'] ?? '');
            if ($nombreCliente === '') {
                responder('error', 'El nombre del cliente es obligatorio');
            }
            $edad = !empty($payload['edad']) ? (int) $payload['edad'] : null;
            $condiciones = trim($payload['condiciones'] ?? '');
            $alergias = trim($payload['alergias'] ?? '');
            $resumenConversacion = trim($payload['resumen_conversacion'] ?? '');
            $productosRecomendadosJson = json_encode($payload['productos_recomendados'] ?? [], JSON_UNESCAPED_UNICODE);
            $productosEvitarJson = json_encode($payload['productos_evitar'] ?? [], JSON_UNESCAPED_UNICODE);
            $recomendacionesGenerales = trim($payload['recomendaciones_generales'] ?? '');

            $stmt = $conexion->prepare(
                "INSERT INTO consultas_bienestar
                    (nombre_cliente, edad, condiciones_reportadas, alergias, resumen_conversacion,
                     productos_recomendados, productos_evitar, recomendaciones_generales)
                 VALUES
                    (:nombre, :edad, :condiciones, :alergias, :resumen,
                     :prod_rec, :prod_evitar, :recomendaciones)"
            );
            try {
                $stmt->execute([
                    ':nombre' => $nombreCliente,
                    ':edad' => $edad,
                    ':condiciones' => $condiciones,
                    ':alergias' => $alergias,
                    ':resumen' => $resumenConversacion,
                    ':prod_rec' => $productosRecomendadosJson,
                    ':prod_evitar' => $productosEvitarJson,
                    ':recomendaciones' => $recomendacionesGenerales
                ]);
            } catch (PDOException $e) {
                // La tabla aún no existía (no se corrió bienestar.sql) — se
                // crea aquí mismo y se reintenta UNA vez, para que guardar
                // nunca falle solo por ese motivo.
                if (strpos($e->getMessage(), "doesn't exist") === false) {
                    throw $e;
                }
                $conexion->exec(
                    "CREATE TABLE IF NOT EXISTS consultas_bienestar (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        nombre_cliente VARCHAR(120) NOT NULL,
                        edad INT NULL,
                        condiciones_reportadas TEXT NULL,
                        alergias TEXT NULL,
                        resumen_conversacion TEXT NULL,
                        productos_recomendados TEXT NULL,
                        productos_evitar TEXT NULL,
                        recomendaciones_generales TEXT NULL,
                        fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
                );
                $stmt->execute([
                    ':nombre' => $nombreCliente,
                    ':edad' => $edad,
                    ':condiciones' => $condiciones,
                    ':alergias' => $alergias,
                    ':resumen' => $resumenConversacion,
                    ':prod_rec' => $productosRecomendadosJson,
                    ':prod_evitar' => $productosEvitarJson,
                    ':recomendaciones' => $recomendacionesGenerales
                ]);
            }

            $id = (int) $conexion->lastInsertId();
            responder('success', 'Consulta guardada con ID: ' . $id, ['id' => $id]);
            break;

        default:
            responder('error', 'Accion no reconocida: ' . $accion);
    }
} catch (PDOException $e) {
    $msg = $e->getMessage();
    if (strpos($msg, 'Duplicate entry') !== false) {
        $msg = 'Ya existe un producto con ese código de barra. Vuelve a intentar guardar (se generará uno nuevo automáticamente).';
    }
    responder('error', $msg);
}