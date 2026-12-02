-- Consultas de solo lectura para el preflight manual en la consola de Railway.
-- No contiene credenciales ni se ejecuta automáticamente desde el repositorio.
SELECT version FROM omnistock_schema_migrations ORDER BY version;
SHOW COLUMNS FROM usuarios LIKE 'tipo_usuario';
SELECT COUNT(*) AS productos_antes FROM productos;
SELECT VERSION() AS mysql_version;
SHOW TABLE STATUS LIKE 'usuarios';
