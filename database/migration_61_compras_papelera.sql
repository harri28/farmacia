-- ============================================================
-- migration_61_compras_papelera.sql
-- Papelera de compras: soft-delete de ordenes de compra.
-- Antes, "Eliminar" borraba la OC fisicamente (DELETE). Ahora la orden se
-- marca eliminado=TRUE (revirtiendo igual su stock/ingreso/cuentas) y queda
-- visible en la pestana "Compras eliminadas" del modulo Compras.
--
-- Agrega columnas a ordenes_compra en TODOS los esquemas sucursal.
-- Idempotente: ADD COLUMN IF NOT EXISTS. Los esquemas NO se llaman
-- 'sucursal_%' (ver CLAUDE.md), por eso se filtra por la tabla.
-- ============================================================

DO $$
DECLARE
    s TEXT;
BEGIN
    FOR s IN
        SELECT table_schema
        FROM information_schema.tables
        WHERE table_name = 'ordenes_compra'
          AND table_schema NOT LIKE 'pg_%'
          AND table_schema NOT IN ('information_schema', 'public')
    LOOP
        EXECUTE format('ALTER TABLE %I.ordenes_compra ADD COLUMN IF NOT EXISTS eliminado BOOLEAN DEFAULT FALSE', s);
        EXECUTE format('ALTER TABLE %I.ordenes_compra ADD COLUMN IF NOT EXISTS eliminado_at TIMESTAMP', s);
        EXECUTE format('ALTER TABLE %I.ordenes_compra ADD COLUMN IF NOT EXISTS eliminado_por INTEGER', s);
        RAISE NOTICE 'Papelera de compras aplicada a %', s;
    END LOOP;
END $$;
