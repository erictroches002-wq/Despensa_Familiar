-- ============================================================================
-- MÓDULO: Recomendaciones de salud para el Asistente Virtual
-- Se integra a tu base db_despensa_familiar ya existente (la que usa
-- conexion.php / api.php). No modifica la tabla `productos`.
--
-- CÓMO USARLO:
-- 1. Abre phpMyAdmin → tu base de datos → pestaña "SQL".
-- 2. Pega y ejecuta este script completo.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1) Condiciones de salud reconocidas por el asistente.
--    `palabras_clave` son los sinónimos (sin tildes, separados por coma) que
--    el asistente busca dentro de lo que escribe o dice el cliente.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS restricciones_salud (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    nombre_condicion VARCHAR(80) NOT NULL UNIQUE,
    descripcion      VARCHAR(255) NULL,
    palabras_clave   VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO restricciones_salud (nombre_condicion, descripcion, palabras_clave) VALUES
    ('Diabetes',
     'Conviene limitar azúcares simples y carbohidratos de alto índice glucémico.',
     'diabetes,diabetico,diabetica,azucar alta,glucosa alta'),
    ('Hipertensión',
     'Conviene limitar el consumo de sodio (sal) y grasas saturadas.',
     'hipertension,presion alta,hipertenso,hipertensa,presion arterial'),
    ('Celiaquía / intolerancia al gluten',
     'Requiere evitar trigo, cebada, centeno y sus derivados.',
     'celiaquia,celiaco,celiaca,gluten,intolerancia al gluten'),
    ('Colesterol alto',
     'Conviene reducir grasas saturadas y grasas trans.',
     'colesterol,trigliceridos,colesterol alto'),
    ('Intolerancia a la lactosa',
     'Requiere evitar o limitar productos lácteos con lactosa.',
     'lactosa,intolerancia a la lactosa,intolerante a la lactosa')
ON DUPLICATE KEY UPDATE descripcion = VALUES(descripcion), palabras_clave = VALUES(palabras_clave);

-- ----------------------------------------------------------------------------
-- 2) Tabla puente: qué producto es apto ("recomendado") o debe evitarse
--    ("evitar") para cada condición.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS producto_restriccion (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    producto_id    INT NOT NULL,
    restriccion_id INT NOT NULL,
    tipo_relacion  ENUM('recomendado','evitar') NOT NULL DEFAULT 'recomendado',
    UNIQUE KEY uq_producto_restriccion (producto_id, restriccion_id, tipo_relacion),
    CONSTRAINT fk_pr_producto    FOREIGN KEY (producto_id)    REFERENCES productos(id)           ON DELETE CASCADE,
    CONSTRAINT fk_pr_restriccion FOREIGN KEY (restriccion_id) REFERENCES restricciones_salud(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 3) AUTO-ETIQUETADO de tus productos YA existentes, buscando palabras típicas
--    en `nombre` y `descripcion`. Esto deja el asistente funcionando de
--    inmediato con tu inventario real, sin trabajo manual. Puedes ajustar o
--    agregar más relaciones a mano después (ver el ejemplo al final).
-- ----------------------------------------------------------------------------

-- Aptos para Diabetes: integral, avena, light, sin azúcar, stevia
INSERT INTO producto_restriccion (producto_id, restriccion_id, tipo_relacion)
SELECT p.id, r.id, 'recomendado'
FROM productos p, restricciones_salud r
WHERE r.nombre_condicion = 'Diabetes'
  AND (p.nombre LIKE '%integral%' OR p.nombre LIKE '%avena%' OR p.nombre LIKE '%light%'
       OR p.nombre LIKE '%sin azucar%' OR p.nombre LIKE '%stevia%'
       OR p.descripcion LIKE '%sin azucar%' OR p.descripcion LIKE '%bajo indice glucemico%')
ON DUPLICATE KEY UPDATE tipo_relacion = VALUES(tipo_relacion);

-- Aptos para Hipertensión: bajo en sodio, sin sal, light
INSERT INTO producto_restriccion (producto_id, restriccion_id, tipo_relacion)
SELECT p.id, r.id, 'recomendado'
FROM productos p, restricciones_salud r
WHERE r.nombre_condicion = 'Hipertensión'
  AND (p.nombre LIKE '%bajo en sodio%' OR p.nombre LIKE '%sin sal%' OR p.nombre LIKE '%light%'
       OR p.descripcion LIKE '%bajo en sodio%' OR p.descripcion LIKE '%sin sal%')
ON DUPLICATE KEY UPDATE tipo_relacion = VALUES(tipo_relacion);

-- Aptos para Celiaquía: explícitamente "sin gluten"
INSERT INTO producto_restriccion (producto_id, restriccion_id, tipo_relacion)
SELECT p.id, r.id, 'recomendado'
FROM productos p, restricciones_salud r
WHERE r.nombre_condicion = 'Celiaquía / intolerancia al gluten'
  AND (p.nombre LIKE '%sin gluten%' OR p.descripcion LIKE '%sin gluten%')
ON DUPLICATE KEY UPDATE tipo_relacion = VALUES(tipo_relacion);

-- Aptos para Colesterol alto: aceite de oliva, avena, light
INSERT INTO producto_restriccion (producto_id, restriccion_id, tipo_relacion)
SELECT p.id, r.id, 'recomendado'
FROM productos p, restricciones_salud r
WHERE r.nombre_condicion = 'Colesterol alto'
  AND (p.nombre LIKE '%oliva%' OR p.nombre LIKE '%avena%' OR p.nombre LIKE '%light%'
       OR p.descripcion LIKE '%grasa monoinsaturada%')
ON DUPLICATE KEY UPDATE tipo_relacion = VALUES(tipo_relacion);

-- Aptos para Intolerancia a la lactosa: deslactosado, sin lactosa
INSERT INTO producto_restriccion (producto_id, restriccion_id, tipo_relacion)
SELECT p.id, r.id, 'recomendado'
FROM productos p, restricciones_salud r
WHERE r.nombre_condicion = 'Intolerancia a la lactosa'
  AND (p.nombre LIKE '%deslactosad%' OR p.nombre LIKE '%sin lactosa%'
       OR p.descripcion LIKE '%deslactosad%' OR p.descripcion LIKE '%sin lactosa%')
ON DUPLICATE KEY UPDATE tipo_relacion = VALUES(tipo_relacion);

-- ----------------------------------------------------------------------------
-- 4) Cómo etiquetar productos A MANO (si el auto-etiquetado no cubre alguno).
--    Busca el id de tu producto en la tabla `productos`, el id de la condición
--    aquí abajo, e inserta la relación:
--      1 = Diabetes | 2 = Hipertensión | 3 = Celiaquía/gluten
--      4 = Colesterol alto | 5 = Intolerancia a la lactosa
-- ----------------------------------------------------------------------------
-- Ejemplo:
-- INSERT INTO producto_restriccion (producto_id, restriccion_id, tipo_relacion)
-- VALUES (14, 1, 'recomendado');
