-- ============================================================
-- migration_62_precio_compra_precision.sql
-- Precision decimal del COSTO de compra (motor de calculo de Compras).
--
-- El proveedor factura por docena/caja; al pasar a precio por unidad y
-- redondear a 2 decimales, el total no cuadraba con la factura (ej. docena
-- 7.00 -> 0.58 x 12 = 6.96 en vez de 7.00). Ampliando el costo unitario a
-- 6 decimales, el subtotal se calcula con el precio real y se redondea solo
-- el subtotal de linea -> cuadra exacto.
--
-- SOLO el lado COSTO/COMPRA. NO se toca venta_detalles (Ventas queda en 2
-- decimales, dinero a cobrar redondo). Ampliar la escala preserva los datos.
--
-- Esquemas sucursal (ver CLAUDE.md: NO se llaman 'sucursal_%').
-- ============================================================

DO $$
DECLARE
    s TEXT;
BEGIN
    FOR s IN
        SELECT table_schema
        FROM information_schema.tables
        WHERE table_name = 'productos'
          AND table_schema NOT LIKE 'pg_%'
          AND table_schema NOT IN ('information_schema', 'public')
    LOOP
        EXECUTE format('ALTER TABLE %I.productos ALTER COLUMN precio_compra TYPE numeric(14,6)', s);
        EXECUTE format('ALTER TABLE %I.orden_compra_detalles ALTER COLUMN precio_unitario TYPE numeric(14,6)', s);
        EXECUTE format('ALTER TABLE %I.ingreso_detalles ALTER COLUMN precio_unitario TYPE numeric(14,6)', s);
        RAISE NOTICE 'Precision de costo ampliada en %', s;
    END LOOP;
END $$;
