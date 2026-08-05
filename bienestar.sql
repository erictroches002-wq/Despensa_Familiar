-- ============================================================================
-- MÓDULO: Asistente de Bienestar (área dedicada, estilo consulta)
-- Ejecuta esto en tu base db_despensa_familiar (phpMyAdmin → pestaña SQL),
-- igual que hiciste con salud_asistente.sql.
--
-- IMPORTANTE: esta tabla guarda información que el cliente reporta por su
-- cuenta (no es un expediente clínico validado por un profesional). Trátala
-- con el mismo cuidado que cualquier dato personal sensible.
-- ============================================================================

CREATE TABLE IF NOT EXISTS consultas_bienestar (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    nombre_cliente          VARCHAR(120) NOT NULL,
    edad                    INT NULL,
    condiciones_reportadas  TEXT NULL,   -- lo que el cliente dijo tener (texto libre)
    alergias                TEXT NULL,
    resumen_conversacion    TEXT NULL,   -- extracto de lo hablado con el asistente
    productos_recomendados  TEXT NULL,   -- JSON: nombres de productos sugeridos
    productos_evitar        TEXT NULL,   -- JSON: nombres de productos a evitar
    recomendaciones_generales TEXT NULL, -- texto libre con el resumen final
    fecha                   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
