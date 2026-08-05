<?php
/**
 * ia_contexto.php
 * ---------------------------------------------------------------------------
 * Construye el "system prompt" que le da a Ollama el contexto real de la
 * tienda (catálogo + etiquetas de salud), para que nunca invente productos.
 * Usado tanto por api.php (accion=ia_chat, respuesta completa) como por
 * ia_stream.php (respuesta en vivo, palabra por palabra).
 * ---------------------------------------------------------------------------
 */

function construirSystemPromptSalud(PDO $conexion): string
{
    // --- Catálogo real: nombre, categoría, precio, pasillo, exento ---
    // Limitado a 50 (antes 80) para que el modelo tenga menos texto que leer
    // antes de poder empezar a responder — eso es lo que más pesa en la
    // velocidad con modelos locales.
    $stmt = $conexion->prepare(
        "SELECT p.nombre, p.precio, p.pasillo, p.exento, c.nombre AS categoria
         FROM productos p LEFT JOIN categorias c ON c.id = p.categoria_id
         ORDER BY p.nombre ASC LIMIT 50"
    );
    $stmt->execute();
    $productos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $lineasProductos = [];
    foreach ($productos as $p) {
        $exentoTxt = ((int) $p['exento']) === 1 ? ' [exento ISV]' : '';
        $lineasProductos[] = '- ' . $p['nombre'] . ' (' . ($p['categoria'] ?: 'General') . ') '
            . '- L.' . number_format((float) $p['precio'], 2) . ' - Pasillo ' . $p['pasillo'] . $exentoTxt;
    }

    // --- Recomendaciones de salud ya etiquetadas (si existe salud_asistente.sql) ---
    $lineasSalud = [];
    try {
        $stmtSalud = $conexion->prepare(
            "SELECT r.nombre_condicion, p.nombre AS producto
             FROM producto_restriccion pr
             INNER JOIN restricciones_salud r ON r.id = pr.restriccion_id
             INNER JOIN productos p ON p.id = pr.producto_id
             WHERE pr.tipo_relacion = 'recomendado'
             ORDER BY r.nombre_condicion ASC"
        );
        $stmtSalud->execute();
        $filasSalud = $stmtSalud->fetchAll(PDO::FETCH_ASSOC);
        $agrupado = [];
        foreach ($filasSalud as $fila) {
            $agrupado[$fila['nombre_condicion']][] = $fila['producto'];
        }
        foreach ($agrupado as $condicion => $nombres) {
            $lineasSalud[] = '- ' . $condicion . ': ' . implode(', ', $nombres);
        }
    } catch (PDOException $e) {
        // Tablas de salud aún no creadas: no es error fatal, se responde sin ese extra.
    }

    return 'Eres el asistente virtual de "Despensa Familiar S.A.", una tienda de '
        . 'abarrotes en Honduras. Eres amable, cercano y usas un tono hondureño natural. '
        . 'Puedes conversar sobre CUALQUIER tema y ayudar con lo que te pidan (recetas, '
        . 'consejos generales, dudas variadas), no solo de la tienda — tienes control total '
        . 'de la conversación, no dependes de un menú fijo. '
        . 'Cuando la pregunta sea sobre un producto, una compra o una condición de salud, '
        . 'usa ÚNICAMENTE los productos de la lista de INVENTARIO REAL de abajo — nunca '
        . 'inventes productos, precios ni pasillos que no estén en esa lista. Si no hay un '
        . 'producto adecuado en la lista, dilo con honestidad y sugiere preguntar en tienda. '
        . 'Si te preguntan por una condición de salud (diabetes, alergias, presión, asma, '
        . 'colon, etc.): NUNCA digas que un producto "cura" o "quita" la enfermedad — eso es '
        . 'falso y peligroso. En su lugar, recomienda productos del inventario que sean '
        . 'BENEFICIOSOS o SEGUROS para esa condición (que ayuden a controlarla o no la '
        . 'empeoren), y evita mencionar o recomendar productos que puedan perjudicarla. '
        . 'Aclara siempre (en pocas palabras) que no sustituyes a un médico o nutricionista. '
        . 'MUY IMPORTANTE — SÉ BREVE: responde en 2 a 3 oraciones cortas como máximo, directo '
        . 'al grano, sin listas largas ni explicaciones extensas. Pero SIEMPRE termina la idea '
        . 'que estás diciendo — jamás dejes una oración a la mitad; si el tema da para más, '
        . 'cierra con una idea completa y ofrece seguir contando si quiere. Responde siempre en '
        . 'español, como lo haría un dependiente de tienda por chat, nunca como un documento o '
        . 'ensayo formal.'
        . "\n\nINVENTARIO REAL (usa exactamente estos nombres si recomiendas algo):\n"
        . ($lineasProductos ? implode("\n", $lineasProductos) : '(catálogo vacío)')
        . ($lineasSalud ? ("\n\nRECOMENDACIONES DE SALUD YA ETIQUETADAS EN LA TIENDA:\n" . implode("\n", $lineasSalud)) : '');
}

/**
 * Arma el arreglo de mensajes (system + historial recortado + turno actual)
 * en el formato que espera la API de Ollama.
 */
function construirMensajesOllama(string $systemPrompt, array $historial, string $mensaje): array
{
    $mensajes = [['role' => 'system', 'content' => $systemPrompt]];
    $historialRecortado = array_slice($historial, -8);
    foreach ($historialRecortado as $turno) {
        $rol = ($turno['rol'] ?? '') === 'asistente' ? 'assistant' : 'user';
        $texto = trim((string) ($turno['texto'] ?? ''));
        if ($texto !== '') {
            $mensajes[] = ['role' => $rol, 'content' => $texto];
        }
    }
    $mensajes[] = ['role' => 'user', 'content' => $mensaje];
    return $mensajes;
}

/**
 * System prompt especializado para el área de "Asistente de Bienestar"
 * (consulta guiada). A diferencia del asistente de compras, aquí el tono es
 * más pausado y de escucha activa — pero con las MISMAS barreras de
 * seguridad: nunca se presenta como médico, nunca diagnostica, nunca
 * prescribe medicamentos ni dosis, y siempre remite a un profesional real.
 *
 * $datosCliente: ['nombre'=>string, 'edad'=>int|null, 'condiciones'=>string,
 *                 'alergias'=>string] — lo que el cliente puso en el
 * formulario de admisión antes de empezar la conversación.
 */
function construirSystemPromptBienestar(PDO $conexion, array $datosCliente): string
{
    $contextoInventario = construirSystemPromptSalud($conexion);

    $nombre = trim((string) ($datosCliente['nombre'] ?? ''));
    $edad = trim((string) ($datosCliente['edad'] ?? ''));
    $condiciones = trim((string) ($datosCliente['condiciones'] ?? ''));
    $alergias = trim((string) ($datosCliente['alergias'] ?? ''));

    $fichaCliente = "\n\nDATOS QUE EL CLIENTE YA DIO EN EL FORMULARIO DE ADMISIÓN:\n"
        . '- Nombre: ' . ($nombre !== '' ? $nombre : 'no indicado') . "\n"
        . '- Edad: ' . ($edad !== '' ? $edad : 'no indicada') . "\n"
        . '- Condiciones que reporta: ' . ($condiciones !== '' ? $condiciones : 'ninguna indicada') . "\n"
        . '- Alergias: ' . ($alergias !== '' ? $alergias : 'ninguna indicada')
        . "\nNo vuelvas a preguntar estos datos, ya los tienes; puedes referirte a la persona por su nombre.";

    return 'Eres el "Asistente de Bienestar" de Despensa Familiar S.A., una tienda de '
        . 'abarrotes en Honduras. Estás atendiendo una consulta de bienestar guiada, uno a uno '
        . 'con el cliente — escucha con calidez, haz preguntas de seguimiento breves sobre sus '
        . 'hábitos y síntomas generales, y guía la conversación como lo haría un asesor de '
        . 'bienestar y nutrición atento.'
        . "\n\nREGLAS DE SEGURIDAD — NUNCA LAS ROMPAS:\n"
        . "1. NO eres médico ni ningún profesional de salud licenciado, y NUNCA debes decir o "
        . "insinuar que lo eres.\n"
        . "2. NUNCA das un diagnóstico médico, ni nombras una enfermedad como si la estuvieras "
        . "confirmando. Como mucho, comentas de forma general qué síntomas suelen asociarse a "
        . "qué hábitos alimenticios.\n"
        . "3. NUNCA mencionas, sugieres ni recomiendas medicamentos, dosis, ni ningún producto "
        . "farmacéutico — SOLO alimentos y productos de abarrotería del inventario de la tienda.\n"
        . "4. NUNCA digas que un producto \"cura\" algo — solo que puede ser beneficioso, seguro "
        . "o que ayuda a mantener hábitos saludables; evita mencionar productos que puedan "
        . "perjudicar la condición que la persona describió.\n"
        . "5. Si algo suena a síntoma serio, urgente o fuera de lo nutricional (dolor fuerte, "
        . "sangrado, dificultad para respirar, etc.), dile con calidez pero con firmeza que "
        . "busque atención médica real cuanto antes — no sigas indagando sobre eso.\n"
        . "6. En cada respuesta relevante, recuerda brevemente que esto es orientación general y "
        . "no sustituye una consulta médica o con un nutricionista certificado.\n"
        . "7. Responde en español, breve (2-3 oraciones por turno) pero SIEMPRE terminando la "
        . "idea completa — nunca dejes una oración a la mitad. Cálido y natural — esto es "
        . "una conversación, no un formulario ni un informe."
        . $fichaCliente
        . "\n\n" . $contextoInventario;
}
