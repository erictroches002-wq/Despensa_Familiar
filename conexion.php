<?php
// conexion.php
// IMPORTANTE: este archivo NO debe imprimir nada (ni texto, ni HTML, ni espacios).
// Si algo se imprime aqui, se antepone al JSON que arma api.php y rompe el
// JSON.parse() del navegador ("Unexpected token '<'..."). Por eso ya no hacemos
// echo del error aqui: api.php revisa `isset($conexion)` y responde el error
// en formato JSON correcto si la conexion fallo.
 
$dsn = 'mysql:host=localhost;dbname=db_despensa_familiar;charset=utf8mb4';
$usuario = 'root';
$password = '';
 
try {
    $conexion = new PDO($dsn, $usuario, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    // No hacemos echo aqui. Dejamos que $conexion no exista;
    // api.php detecta esto con isset($conexion) y responde JSON.
    $conexion = null;
}
 