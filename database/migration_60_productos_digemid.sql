-- ============================================================
-- migration_60_productos_digemid.sql
-- Informacion sanitaria DIGEMID en la ficha del producto.
-- Conecta de verdad la card "Informacion de Medicamentos" del modulo
-- Inventario, que hasta ahora estaba maquetada pero sin persistencia.
--
-- Agrega columnas a productos en TODOS los esquemas sucursal_*.
-- Idempotente: ADD COLUMN IF NOT EXISTS.
--
-- condicion_venta: sin_receta | con_receta | con_receta_retenida |
--                  con_receta_especial (estupefacientes/psicotropicos)
-- ============================================================

DO $$
DECLARE
    s TEXT;
BEGIN
    FOR s IN
        SELECT c.table_schema
        FROM information_schema.tables c
        WHERE c.table_name = 'productos'
          AND c.table_schema NOT LIKE 'pg_%'
          AND c.table_schema NOT IN ('information_schema', 'public')
    LOOP
        EXECUTE format('ALTER TABLE %I.productos ADD COLUMN IF NOT EXISTS digemid_codigo VARCHAR(50)', s);
        EXECUTE format('ALTER TABLE %I.productos ADD COLUMN IF NOT EXISTS digemid_precio DECIMAL(10,2)', s);
        EXECUTE format('ALTER TABLE %I.productos ADD COLUMN IF NOT EXISTS registro_sanitario VARCHAR(100)', s);
        EXECUTE format('ALTER TABLE %I.productos ADD COLUMN IF NOT EXISTS registro_sanitario_vence DATE', s);
        EXECUTE format('ALTER TABLE %I.productos ADD COLUMN IF NOT EXISTS condicion_venta VARCHAR(30)', s);
        EXECUTE format('ALTER TABLE %I.productos ADD COLUMN IF NOT EXISTS principio_activo VARCHAR(255)', s);
        EXECUTE format('ALTER TABLE %I.productos ADD COLUMN IF NOT EXISTS concentracion VARCHAR(100)', s);
        EXECUTE format('ALTER TABLE %I.productos ADD COLUMN IF NOT EXISTS forma_farmaceutica VARCHAR(100)', s);
        EXECUTE format('ALTER TABLE %I.productos ADD COLUMN IF NOT EXISTS presentacion_farmaceutica VARCHAR(150)', s);
        RAISE NOTICE 'DIGEMID aplicado a %', s;
    END LOOP;
END $$;
