<?php
// 1. Cabeceras CORS para permitir la comunicación con el navegador
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
header("Content-Type: application/json");

// Manejo de peticiones OPTIONS (necesario para CORS)
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    exit;
}

// 2. Conexión a la base de datos
require_once 'conexion.php';

if (!isset($conexion)) {
    echo json_encode(["status" => "error", "message" => "Error de conexión a la base de datos"]);
    exit;
}

// 3. Obtener y decodificar los datos JSON enviados desde el JavaScript
$json = file_get_contents('php://input');
$data = json_decode($json, true);

if (!$data || !isset($data['tipo'])) {
    echo json_encode(["status" => "error", "message" => "Datos inválidos"]);
    exit;
}

// 4. Lógica para guardar la factura
if ($data['tipo'] === 'guardar_factura') {
    $factura = $data['datos'];

    $nombre_cliente = $factura['cliente'] ?? 'Cliente Desconocido';
    $rtn_dni = $factura['documento'] ?? '';
    $email = $factura['correo'] ?? '';
    $metodo_pago = $factura['metodo'] ?? 'Efectivo';
    $subtotal = (float) ($factura['subtotal'] ?? 0);
    $isv = (float) ($factura['isv'] ?? 0);
    $total = (float) ($factura['total'] ?? ($subtotal + $isv));

    // Descuento del 10% si el total es mayor o igual a 800 Lempiras
    if ($total >= 800) {
        $total = round($total * 0.90, 2);
    }

    $fecha = $factura['fecha'] ?? date('Y-m-d H:i:s');
    $datos_items = json_encode($factura['items'] ?? [], JSON_UNESCAPED_UNICODE);

    try {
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

        echo json_encode([
            "status" => "success",
            "message" => "Factura guardada con ID: " . $conexion->lastInsertId()
        ]);
    } catch (PDOException $e) {
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
}
?>
