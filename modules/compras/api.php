<?php
// ============================================================
// ARCHIVO: farmacia/modules/compras/api.php
// ============================================================

header('Content-Type: application/json; charset=UTF-8');
require_once '../../config/database.php';
requireApiAuth(['admin', 'gerente', 'cajero']);

$action = $_GET['action'] ?? '';
$db     = getDB();

function generarNumeroOrden(PDO $db): string {
    // Mismo patron que generarNumeroVenta()/generarNumeroIngreso() en
    // config/database.php: prefijo y conteo se derivan del mismo reloj
    // (PHP), via MAX(...) sobre el propio numero_orden -- nunca comparando
    // contra CURRENT_DATE/created_at (reloj de Postgres). Mezclar ambos
    // relojes causaba colisiones de numero_orden cuando PHP y Postgres
    // no estan perfectamente sincronizados (confirmado en produccion
    // 2026-08-05: PHP iba 1 hora adelantado de Postgres/sistema).
    // Numeración correlativa global: OC-0001, OC-0002, ... (sin fecha).
    // Se llama dentro de la transacción de orden_crear, que ya toma
    // pg_advisory_xact_lock para serializar la generación.
    $prefijo = 'OC-';
    $stmt = $db->prepare("
        SELECT COALESCE(MAX(CAST(SUBSTRING(numero_orden FROM '[0-9]+$') AS INTEGER)), 0) AS ultimo
        FROM ordenes_compra
        WHERE numero_orden LIKE :prefijo
    ");
    $stmt->execute([':prefijo' => $prefijo . '%']);
    $ultimo = (int) ($stmt->fetch()['ultimo'] ?? 0);
    return $prefijo . str_pad((string) ($ultimo + 1), 4, '0', STR_PAD_LEFT);
}

switch ($action) {

    // ----------------------------------------------------------------
    // STATS
    // ----------------------------------------------------------------
    case 'stats':
        try {
            $row = $db->query("
                SELECT
                    (SELECT COUNT(*) FROM ordenes_compra WHERE estado NOT IN ('cancelada','recibida') AND COALESCE(eliminado,FALSE)=FALSE) AS ordenes_activas,
                    (SELECT COUNT(*) FROM ordenes_compra WHERE estado = 'pendiente' AND COALESCE(eliminado,FALSE)=FALSE)                AS ordenes_pendientes,
                    (SELECT COALESCE(SUM(monto_pendiente),0) FROM cuentas_por_pagar WHERE estado IN ('pendiente','parcial')) AS total_por_pagar,
                    (SELECT COUNT(*) FROM cuentas_por_pagar WHERE estado IN ('pendiente','parcial'))  AS cuentas_pendientes,
                    (SELECT COUNT(*) FROM cuentas_por_pagar WHERE estado = 'vencido')                AS cuentas_vencidas,
                    (SELECT COALESCE(SUM(total),0) FROM ordenes_compra
                        WHERE created_at >= date_trunc('month', CURRENT_DATE) AND COALESCE(eliminado,FALSE)=FALSE) AS compras_mes
            ")->fetch();
            echo json_encode($row);
        } catch (Exception $e) {
            jsonResponse(['error' => true, 'message' => 'Tablas no inicializadas. Ejecuta la migración.', 'detail' => $e->getMessage()], 500);
        }
        break;

    // ----------------------------------------------------------------
    // ÓRDENES DE COMPRA
    // ----------------------------------------------------------------
    case 'ordenes_listar':
        try {
            $estado = $_GET['estado'] ?? '';
            $q      = trim($_GET['q'] ?? '');
            $conds  = ["COALESCE(oc.eliminado, FALSE) = FALSE"]; // papelera fuera del listado normal
            $params = [];
            if ($estado) {
                $conds[] = "oc.estado = :estado";
                $params[':estado'] = $estado;
            }
            if ($q !== '') {
                $conds[] = "(oc.numero_orden ILIKE :q1 OR p.razon_social ILIKE :q2 OR p.ruc ILIKE :q3
                             OR oc.observaciones ILIKE :q4
                             OR EXISTS (SELECT 1 FROM orden_compra_detalles dq
                                        JOIN productos pq ON pq.id = dq.producto_id
                                        WHERE dq.orden_id = oc.id
                                          AND (pq.nombre ILIKE :q5 OR pq.codigo ILIKE :q6)))";
                $like = '%' . $q . '%';
                foreach (['q1','q2','q3','q4','q5','q6'] as $k) $params[':' . $k] = $like;
            }
            $where = $conds ? 'WHERE ' . implode(' AND ', $conds) : '';
            $stmt   = $db->prepare("
                SELECT oc.id, oc.numero_orden, oc.estado, oc.tipo_pago, oc.dias_credito,
                       oc.subtotal, oc.igv, oc.costo_envio, oc.total, oc.fecha_entrega, oc.observaciones, oc.created_at,
                       p.razon_social AS proveedor, p.ruc,
                       COUNT(d.id) AS total_items
                FROM ordenes_compra oc
                LEFT JOIN proveedores p ON p.id = oc.proveedor_id
                LEFT JOIN orden_compra_detalles d ON d.orden_id = oc.id
                {$where}
                GROUP BY oc.id, p.razon_social, p.ruc
                ORDER BY oc.created_at DESC
            ");
            $stmt->execute($params);
            echo json_encode($stmt->fetchAll());
        } catch (Exception $e) {
            jsonResponse(['error' => true, 'message' => 'Error al listar órdenes: ' . $e->getMessage()], 500);
        }
        break;

    case 'ordenes_eliminadas_listar':
        try {
            $q      = trim($_GET['q'] ?? '');
            $conds  = ["COALESCE(oc.eliminado, FALSE) = TRUE"];
            $params = [];
            if ($q !== '') {
                $conds[] = "(oc.numero_orden ILIKE :q1 OR p.razon_social ILIKE :q2 OR p.ruc ILIKE :q3 OR oc.numero_factura ILIKE :q4)";
                $like = '%' . $q . '%';
                foreach (['q1','q2','q3','q4'] as $k) $params[':' . $k] = $like;
            }
            $where = 'WHERE ' . implode(' AND ', $conds);
            $stmt  = $db->prepare("
                SELECT oc.id, oc.numero_orden, oc.estado, oc.tipo_pago, oc.total,
                       oc.numero_factura, oc.created_at, oc.eliminado_at,
                       p.razon_social AS proveedor, p.ruc,
                       u.nombre AS eliminado_por_nombre,
                       COUNT(d.id) AS total_items
                FROM ordenes_compra oc
                LEFT JOIN proveedores p ON p.id = oc.proveedor_id
                LEFT JOIN public.usuarios u ON u.id = oc.eliminado_por
                LEFT JOIN orden_compra_detalles d ON d.orden_id = oc.id
                {$where}
                GROUP BY oc.id, p.razon_social, p.ruc, u.nombre
                ORDER BY oc.eliminado_at DESC NULLS LAST, oc.id DESC
            ");
            $stmt->execute($params);
            echo json_encode($stmt->fetchAll());
        } catch (Exception $e) {
            jsonResponse(['error' => true, 'message' => 'Error al listar compras eliminadas: ' . $e->getMessage()], 500);
        }
        break;

    case 'orden_detalle':
        $id   = intval($_GET['id'] ?? 0);
        $oc   = $db->prepare("
            SELECT oc.*, p.razon_social AS proveedor, p.ruc, p.telefono AS prov_tel
            FROM ordenes_compra oc
            LEFT JOIN proveedores p ON p.id = oc.proveedor_id
            WHERE oc.id = :id
        ");
        $oc->execute([':id' => $id]);
        $orden = $oc->fetch();
        if (!$orden) jsonResponse(['error' => true, 'message' => 'Orden no encontrada'], 404);

        $items = $db->prepare("
            SELECT d.*, pr.nombre AS producto_nombre, pr.codigo
            FROM orden_compra_detalles d
            LEFT JOIN productos pr ON pr.id = d.producto_id
            WHERE d.orden_id = :id
        ");
        $items->execute([':id' => $id]);
        $orden['items'] = $items->fetchAll();
        echo json_encode($orden);
        break;

    case 'orden_crear':
        $d = json_decode(file_get_contents('php://input'), true);
        if (empty($d['proveedor_id']) || empty($d['items'])) {
            jsonResponse(['error' => true, 'message' => 'Proveedor e ítems son requeridos'], 400);
        }

        // Motor de calculo (migration_62): el subtotal de cada linea se calcula
        // con el precio unitario REAL (sin redondear, ej. 0.583333) y se redondea
        // a 2 decimales; luego se suman los subtotales ya redondeados. Asi el
        // total cuadra con la factura del proveedor (docena 7.00 -> 12 u -> 7.00).
        $subtotal = 0;
        foreach ($d['items'] as $item) {
            $subtotal += round(floatval($item['cantidad']) * floatval($item['precio_unitario']), 2);
        }
        // Ordenes de compra simples: sin IGV. El costo de envio se suma al
        // total de la orden (y por lo tanto a la cuenta por pagar / ingreso),
        // pero NO se reparte entre los items ni afecta su precio_compra.
        $costoEnvio = floatval($d['costo_envio'] ?? 0);
        $total = $subtotal + $costoEnvio;

        $tipoPago = $d['tipo_pago'] ?? 'efectivo';

        $db->beginTransaction();
        try {
            // Serializa la generacion del numero de orden: sin este lock,
            // dos requests casi simultaneos (doble clic, reintento de red)
            // pueden leer el mismo COUNT(*) en generarNumeroOrden() y
            // ambos intentar el mismo numero_orden -- el segundo choca con
            // la unique constraint. El lock es de duracion de transaccion
            // (se libera solo en commit/rollback), asi que el segundo
            // request simplemente espera a que el primero termine.
            $db->exec("SELECT pg_advisory_xact_lock(hashtext('ordenes_compra_numero_orden'))");

            // Registrar una Orden de Compra es simple e inmediato: no hay
            // paso de "Aprobar"/"Recibir mercadería" (se eliminaron, no
            // tenian quien los aprobara en la practica) -- el stock se suma
            // de una vez, junto con el Ingreso en Almacen y, si es a
            // credito, la Cuenta por Pagar, que antes se generaban recien
            // al "recibir".
            $ins = $db->prepare("
                INSERT INTO ordenes_compra
                    (numero_orden, proveedor_id, usuario_id, estado, tipo_pago, dias_credito,
                     subtotal, igv, costo_envio, total, numero_factura, observaciones, fecha_entrega)
                VALUES (:num, :pid, :uid, 'recibida', :tp, :dc, :sub, 0, :env, :tot, :nf, :obs, :fe)
                RETURNING id
            ");
            $ins->execute([
                ':num' => generarNumeroOrden($db),
                ':pid' => intval($d['proveedor_id']),
                ':uid' => sesionId(),
                ':tp'  => $tipoPago,
                ':dc'  => intval($d['dias_credito'] ?? 0),
                ':sub' => $subtotal,
                ':env' => $costoEnvio,
                ':tot' => $total,
                ':nf'  => trim($d['numero_factura'] ?? '') ?: null,
                ':obs' => trim($d['observaciones'] ?? ''),
                ':fe'  => $d['fecha_entrega'] ?: null,
            ]);
            $orden_id = $ins->fetch()['id'];

            // Ingreso en Almacen que respalda la compra (mismo numero de
            // formato que ya usaba orden_recibir).
            $num_ing  = generarNumeroIngreso($db);
            $insIng = $db->prepare("
                INSERT INTO ingresos (numero_ingreso, proveedor_id, usuario_id, total, estado, tipo_pago, orden_compra_id, observaciones)
                VALUES (:num, :pid, :uid, :tot, 'completado', :tp, :oid, :obs)
                RETURNING id
            ");
            $insIng->execute([
                ':num' => $num_ing,
                ':pid' => intval($d['proveedor_id']),
                ':uid' => sesionId(),
                ':tot' => $total,
                ':tp'  => $tipoPago,
                ':oid' => $orden_id,
                ':obs' => trim($d['observaciones'] ?? ''),
            ]);
            $ingreso_id = $insIng->fetch()['id'];

            foreach ($d['items'] as $item) {
                $sub_item   = round(floatval($item['cantidad']) * floatval($item['precio_unitario']), 2);
                $productoId = intval($item['producto_id'] ?? 0) ?: null;
                $db->prepare("
                    INSERT INTO orden_compra_detalles
                        (orden_id, producto_id, descripcion, unidad_medida, cantidad, precio_unitario, subtotal)
                    VALUES (:oid, :pid, :desc, :um, :qty, :pu, :sub)
                ")->execute([
                    ':oid'  => $orden_id,
                    ':pid'  => $productoId,
                    ':desc' => trim($item['descripcion'] ?? ''),
                    ':um'   => trim($item['unidad_medida'] ?? ''),
                    ':qty'  => intval($item['cantidad']),
                    ':pu'   => floatval($item['precio_unitario']),
                    ':sub'  => $sub_item,
                ]);

                if ($productoId) {
                    $db->prepare("
                        INSERT INTO ingreso_detalles (ingreso_id, producto_id, cantidad, precio_unitario, subtotal)
                        VALUES (:iid, :pid, :qty, :pu, :sub)
                    ")->execute([
                        ':iid' => $ingreso_id,
                        ':pid' => $productoId,
                        ':qty' => intval($item['cantidad']),
                        ':pu'  => floatval($item['precio_unitario']),
                        ':sub' => $sub_item,
                    ]);
                    // El stock siempre se suma. El precio_compra SOLO se
                    // actualiza si el precio unitario es > 0, para no borrar
                    // accidentalmente el precio del producto cuando la fila
                    // viene con "P. Unitario" en 0 (ej. no se escribio precio).
                    $precioUnit = floatval($item['precio_unitario']);
                    if ($precioUnit > 0) {
                        $db->prepare("UPDATE productos SET stock = stock + :qty, precio_compra = :pu WHERE id = :id")
                           ->execute([
                               ':qty' => intval($item['cantidad']),
                               ':pu'  => $precioUnit,
                               ':id'  => $productoId,
                           ]);
                    } else {
                        $db->prepare("UPDATE productos SET stock = stock + :qty WHERE id = :id")
                           ->execute([
                               ':qty' => intval($item['cantidad']),
                               ':id'  => $productoId,
                           ]);
                    }
                }
            }

            if ($tipoPago === 'credito') {
                $diasCredito = intval($d['dias_credito'] ?? 0);
                $vence = $diasCredito ? date('Y-m-d', strtotime("+{$diasCredito} days")) : null;
                $db->prepare("
                    INSERT INTO cuentas_por_pagar
                        (proveedor_id, ingreso_id, orden_compra_id, numero_doc, monto_total, monto_pendiente, estado, fecha_vencimiento)
                    VALUES (:pid, :iid, :oid, :doc, :mt, :mp, 'pendiente', :fv)
                ")->execute([
                    ':pid' => intval($d['proveedor_id']),
                    ':iid' => $ingreso_id,
                    ':oid' => $orden_id,
                    ':doc' => trim($d['numero_factura'] ?? ''),
                    ':mt'  => $total,
                    ':mp'  => $total,
                    ':fv'  => $vence,
                ]);
            }

            $db->commit();
            $num_orden = $db->prepare("SELECT numero_orden FROM ordenes_compra WHERE id = :id");
            $num_orden->execute([':id' => $orden_id]);
            jsonResponse(['error' => false, 'message' => 'Orden creada. Stock actualizado.', 'id' => $orden_id, 'numero' => $num_orden->fetchColumn()]);
        } catch (Exception $e) {
            $db->rollBack();
            jsonResponse(['error' => true, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
        break;

    case 'orden_cambiar_estado':
        $d  = json_decode(file_get_contents('php://input'), true);
        $id = intval($d['id'] ?? 0);
        $estados_validos = ['borrador', 'pendiente', 'aprobada', 'cancelada'];
        if (!$id || !in_array($d['estado'] ?? '', $estados_validos)) {
            jsonResponse(['error' => true, 'message' => 'Estado no válido'], 400);
        }
        $db->prepare("UPDATE ordenes_compra SET estado = :e WHERE id = :id")
           ->execute([':e' => $d['estado'], ':id' => $id]);
        jsonResponse(['error' => false, 'message' => 'Estado actualizado']);
        break;

    case 'orden_actualizar_envio':
        requireApiAuth(['admin', 'gerente']);
        $d  = json_decode(file_get_contents('php://input'), true);
        $id = intval($d['id'] ?? 0);
        if (!$id || !isset($d['costo_envio']) || !is_numeric($d['costo_envio']) || floatval($d['costo_envio']) < 0) {
            jsonResponse(['error' => true, 'message' => 'Costo de envío no válido'], 400);
        }
        $nuevoEnvio = round(floatval($d['costo_envio']), 2);

        $db->beginTransaction();
        try {
            $s = $db->prepare("SELECT numero_orden, estado, subtotal, igv, costo_envio FROM ordenes_compra WHERE id = :id FOR UPDATE");
            $s->execute([':id' => $id]);
            $oc = $s->fetch();
            if (!$oc) {
                $db->rollBack();
                jsonResponse(['error' => true, 'message' => 'Orden no encontrada'], 404);
            }
            if ($oc['estado'] === 'cancelada') {
                $db->rollBack();
                jsonResponse(['error' => true, 'message' => 'No se puede editar una orden cancelada'], 400);
            }

            $nuevoTotal = floatval($oc['subtotal']) + floatval($oc['igv']) + $nuevoEnvio;

            // Cuenta por pagar vinculada (solo existe si la orden es a credito):
            // el nuevo total no puede quedar por debajo de lo ya pagado.
            $c = $db->prepare("SELECT id, monto_pagado FROM cuentas_por_pagar WHERE orden_compra_id = :id FOR UPDATE");
            $c->execute([':id' => $id]);
            $cuenta = $c->fetch();
            if ($cuenta && $nuevoTotal + 0.001 < floatval($cuenta['monto_pagado'])) {
                $db->rollBack();
                jsonResponse(['error' => true, 'message' => 'El nuevo total (S/ ' . number_format($nuevoTotal, 2) . ') es menor a lo ya pagado (S/ ' . number_format(floatval($cuenta['monto_pagado']), 2) . ')'], 400);
            }

            $db->prepare("UPDATE ordenes_compra SET costo_envio = :env, total = :tot WHERE id = :id")
               ->execute([':env' => $nuevoEnvio, ':tot' => $nuevoTotal, ':id' => $id]);
            $db->prepare("UPDATE ingresos SET total = :tot WHERE orden_compra_id = :id")
               ->execute([':tot' => $nuevoTotal, ':id' => $id]);

            if ($cuenta) {
                $pendiente = max(0, $nuevoTotal - floatval($cuenta['monto_pagado']));
                $estadoCpp = $pendiente <= 0.001 ? 'pagado' : (floatval($cuenta['monto_pagado']) > 0 ? 'parcial' : 'pendiente');
                $db->prepare("
                    UPDATE cuentas_por_pagar
                    SET monto_total = :mt, monto_pendiente = :mp, estado = :est
                    WHERE id = :cid
                ")->execute([':mt' => $nuevoTotal, ':mp' => $pendiente, ':est' => $estadoCpp, ':cid' => $cuenta['id']]);
            }

            $db->commit();
            registrarAuditoria(
                'editar_envio_orden_compra', 'compras',
                "Orden {$oc['numero_orden']}: envío S/ " . number_format(floatval($oc['costo_envio']), 2) . " → S/ " . number_format($nuevoEnvio, 2)
            );
            jsonResponse(['error' => false, 'message' => 'Costo de envío actualizado']);
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            jsonResponse(['error' => true, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
        break;

    case 'orden_eliminar':
        // Borrado definitivo: revierte el stock que sumó la compra, elimina
        // cuentas por pagar, ingreso de almacén y la orden. Solo admin/gerente.
        // Todas las órdenes suman stock al crearse (también las canceladas,
        // porque cancelar no revierte stock), así que la reversión aplica siempre.
        requireApiAuth(['admin', 'gerente']);
        $d       = json_decode(file_get_contents('php://input'), true);
        $id      = intval($d['id'] ?? 0);
        $forzar  = !empty($d['forzar_stock_negativo']);
        if (!$id) {
            jsonResponse(['error' => true, 'message' => 'ID no válido'], 400);
        }

        $db->beginTransaction();
        try {
            $s = $db->prepare("SELECT numero_orden FROM ordenes_compra WHERE id = :id FOR UPDATE");
            $s->execute([':id' => $id]);
            $oc = $s->fetch();
            if (!$oc) {
                $db->rollBack();
                jsonResponse(['error' => true, 'message' => 'Orden no encontrada'], 404);
            }

            // Guarda: no borrar si hay pagos a proveedor registrados
            $p = $db->prepare("
                SELECT COUNT(*) FROM pagos_proveedor pp
                JOIN cuentas_por_pagar cpp ON cpp.id = pp.cuenta_id
                WHERE cpp.orden_compra_id = :id
            ");
            $p->execute([':id' => $id]);
            if ((int) $p->fetchColumn() > 0) {
                $db->rollBack();
                jsonResponse(['error' => true, 'message' => 'La orden tiene pagos a proveedor registrados; no se puede eliminar'], 400);
            }

            // Productos cuyo stock quedaría negativo al revertir
            $n = $db->prepare("
                SELECT p.nombre, p.stock, d.cantidad
                FROM orden_compra_detalles d
                JOIN productos p ON p.id = d.producto_id
                WHERE d.orden_id = :id AND p.stock < d.cantidad
            ");
            $n->execute([':id' => $id]);
            $negativos = $n->fetchAll();
            if ($negativos && !$forzar) {
                // No se borra: el usuario debe confirmar explícitamente el stock negativo
                $db->rollBack();
                jsonResponse([
                    'error' => true,
                    'requiere_confirmacion' => true,
                    'negativos' => $negativos,
                    'message' => 'Al revertir la orden, el stock quedaría negativo en algunos productos.',
                ], 409);
            }

            // 1) Revertir stock
            $db->prepare("
                UPDATE productos p
                SET stock = p.stock - d.cantidad
                FROM orden_compra_detalles d
                WHERE d.orden_id = :id AND d.producto_id = p.id
            ")->execute([':id' => $id]);

            // 2) Cuentas por pagar y pagos (sin pagos, verificado arriba)
            $db->prepare("DELETE FROM pagos_proveedor WHERE cuenta_id IN (SELECT id FROM cuentas_por_pagar WHERE orden_compra_id = :id)")->execute([':id' => $id]);
            $db->prepare("DELETE FROM cuentas_por_pagar WHERE orden_compra_id = :id")->execute([':id' => $id]);

            // 3) Ingreso de almacén vinculado
            $db->prepare("DELETE FROM ingreso_detalles WHERE ingreso_id IN (SELECT id FROM ingresos WHERE orden_compra_id = :id)")->execute([':id' => $id]);
            $db->prepare("DELETE FROM ingresos WHERE orden_compra_id = :id")->execute([':id' => $id]);

            // 4) Soft-delete: la orden y su detalle se CONSERVAN (marcados como
            // eliminados) para la pestana "Compras eliminadas". El efecto real
            // de la compra ya se revirtio arriba (stock/ingreso/cuentas).
            $db->prepare("
                UPDATE ordenes_compra
                SET eliminado = TRUE, eliminado_at = NOW(), eliminado_por = :uid
                WHERE id = :id
            ")->execute([':uid' => sesionId(), ':id' => $id]);

            $db->commit();
            $detalle = "Orden {$oc['numero_orden']} eliminada (stock revertido)";
            if ($negativos) {
                $detalle .= '. Stock negativo confirmado en: ' . implode(', ', array_column($negativos, 'nombre'));
            }
            registrarAuditoria('eliminar_orden_compra', 'compras', $detalle);
            jsonResponse(['error' => false, 'message' => 'Orden eliminada y stock revertido']);
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            jsonResponse(['error' => true, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
        break;

    // ----------------------------------------------------------------
    // CUENTAS POR PAGAR
    // ----------------------------------------------------------------
    case 'cuentas_listar':
        // Actualizar vencidas antes de listar
        $db->exec("
            UPDATE cuentas_por_pagar
            SET estado = 'vencido'
            WHERE fecha_vencimiento < CURRENT_DATE AND estado IN ('pendiente','parcial')
        ");
        $stmt = $db->query("
            SELECT cpp.id, cpp.numero_doc, cpp.monto_total, cpp.monto_pagado, cpp.monto_pendiente,
                   cpp.estado, cpp.fecha_vencimiento, cpp.created_at,
                   p.razon_social AS proveedor, p.ruc,
                   oc.numero_orden, i.numero_ingreso,
                   CASE WHEN cpp.fecha_vencimiento < CURRENT_DATE AND cpp.estado IN ('pendiente','parcial')
                        THEN TRUE ELSE FALSE END AS vencida
            FROM cuentas_por_pagar cpp
            LEFT JOIN proveedores p  ON p.id  = cpp.proveedor_id
            LEFT JOIN ordenes_compra oc ON oc.id = cpp.orden_compra_id
            LEFT JOIN ingresos i     ON i.id  = cpp.ingreso_id
            ORDER BY cpp.fecha_vencimiento ASC NULLS LAST, cpp.created_at DESC
        ");
        echo json_encode($stmt->fetchAll());
        break;

    case 'cuenta_detalle':
        $id   = intval($_GET['id'] ?? 0);
        $cpp  = $db->prepare("
            SELECT cpp.*, p.razon_social AS proveedor
            FROM cuentas_por_pagar cpp
            LEFT JOIN proveedores p ON p.id = cpp.proveedor_id
            WHERE cpp.id = :id
        ");
        $cpp->execute([':id' => $id]);
        $cuenta = $cpp->fetch();
        if (!$cuenta) jsonResponse(['error' => true, 'message' => 'Cuenta no encontrada'], 404);

        $pagos = $db->prepare("SELECT * FROM pagos_proveedor WHERE cuenta_id = :id ORDER BY created_at DESC");
        $pagos->execute([':id' => $id]);
        $cuenta['pagos'] = $pagos->fetchAll();
        echo json_encode($cuenta);
        break;

    case 'registrar_pago':
        $d = json_decode(file_get_contents('php://input'), true);
        $cuenta_id = intval($d['cuenta_id'] ?? 0);
        $monto     = floatval($d['monto'] ?? 0);
        if (!$cuenta_id || $monto <= 0) {
            jsonResponse(['error' => true, 'message' => 'Datos inválidos'], 400);
        }

        $cpp = $db->prepare("SELECT * FROM cuentas_por_pagar WHERE id = :id");
        $cpp->execute([':id' => $cuenta_id]);
        $cuenta = $cpp->fetch();
        if (!$cuenta) jsonResponse(['error' => true, 'message' => 'Cuenta no encontrada'], 404);
        if ($monto > floatval($cuenta['monto_pendiente'])) {
            jsonResponse(['error' => true, 'message' => 'El monto excede el pendiente'], 400);
        }

        $db->beginTransaction();
        try {
            $db->prepare("
                INSERT INTO pagos_proveedor (cuenta_id, monto, metodo_pago, referencia, usuario_id, notas)
                VALUES (:cid, :m, :mp, :ref, :uid, :notas)
            ")->execute([
                ':cid'   => $cuenta_id,
                ':m'     => $monto,
                ':mp'    => $d['metodo_pago'] ?? 'efectivo',
                ':ref'   => trim($d['referencia'] ?? ''),
                ':uid'   => sesionId(),
                ':notas' => trim($d['notas'] ?? ''),
            ]);

            $nuevo_pagado    = floatval($cuenta['monto_pagado']) + $monto;
            $nuevo_pendiente = floatval($cuenta['monto_total'])  - $nuevo_pagado;
            $nuevo_estado    = $nuevo_pendiente <= 0 ? 'pagado' : 'parcial';

            $db->prepare("
                UPDATE cuentas_por_pagar
                SET monto_pagado = :mp, monto_pendiente = :mpend, estado = :est
                WHERE id = :id
            ")->execute([':mp' => $nuevo_pagado, ':mpend' => max(0, $nuevo_pendiente), ':est' => $nuevo_estado, ':id' => $cuenta_id]);

            $db->commit();
            jsonResponse(['error' => false, 'message' => 'Pago registrado', 'estado' => $nuevo_estado]);
        } catch (Exception $e) {
            $db->rollBack();
            jsonResponse(['error' => true, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
        break;

    // ----------------------------------------------------------------
    // CUENTAS POR COBRAR
    // ----------------------------------------------------------------
    case 'stats_cobrar':
        try {
            $row = $db->query("
                SELECT
                    (SELECT COUNT(*) FROM cuentas_por_cobrar WHERE estado IN ('pendiente','parcial'))           AS pendientes,
                    (SELECT COALESCE(SUM(monto_pendiente),0) FROM cuentas_por_cobrar WHERE estado IN ('pendiente','parcial')) AS total_por_cobrar,
                    (SELECT COUNT(*) FROM cuentas_por_cobrar WHERE estado = 'vencido')                          AS vencidas
            ")->fetch();
            echo json_encode($row);
        } catch (Exception $e) {
            jsonResponse(['error' => true, 'message' => 'Tablas no inicializadas. Ejecuta la migración.'], 500);
        }
        break;

    case 'cuentas_cobrar_listar':
        try {
            $db->exec("
                UPDATE cuentas_por_cobrar
                SET estado = 'vencido'
                WHERE fecha_vencimiento < CURRENT_DATE AND estado IN ('pendiente','parcial')
            ");
            $estado = $_GET['estado'] ?? '';
            $where  = $estado ? "WHERE cpc.estado = :estado" : '';
            $params = $estado ? [':estado' => $estado] : [];
            $stmt   = $db->prepare("
                SELECT cpc.id, cpc.numero_doc, cpc.monto_total, cpc.monto_pagado, cpc.monto_pendiente,
                       cpc.estado, cpc.fecha_vencimiento, cpc.notas, cpc.created_at,
                       TRIM(COALESCE(cl.nombres,'') || ' ' || COALESCE(cl.apellidos,'')) AS cliente,
                       cl.dni, cl.telefono,
                       v.numero_venta
                FROM cuentas_por_cobrar cpc
                LEFT JOIN clientes cl ON cl.id = cpc.cliente_id
                LEFT JOIN ventas   v  ON v.id  = cpc.venta_id
                {$where}
                ORDER BY cpc.fecha_vencimiento ASC NULLS LAST, cpc.created_at DESC
            ");
            $stmt->execute($params);
            echo json_encode($stmt->fetchAll());
        } catch (Exception $e) {
            jsonResponse(['error' => true, 'message' => $e->getMessage()], 500);
        }
        break;

    case 'cuenta_cobrar_detalle':
        $id = intval($_GET['id'] ?? 0);
        if (!$id) jsonResponse(['error' => true, 'message' => 'ID inválido'], 400);
        try {
            $cpc = $db->prepare("
                SELECT cpc.*, TRIM(COALESCE(cl.nombres,'') || ' ' || COALESCE(cl.apellidos,'')) AS cliente
                FROM cuentas_por_cobrar cpc
                LEFT JOIN clientes cl ON cl.id = cpc.cliente_id
                WHERE cpc.id = :id
            ");
            $cpc->execute([':id' => $id]);
            $cuenta = $cpc->fetch();
            if (!$cuenta) jsonResponse(['error' => true, 'message' => 'Cuenta no encontrada'], 404);
            $cobros = $db->prepare("SELECT * FROM cobros_cliente WHERE cuenta_id = :id ORDER BY created_at DESC");
            $cobros->execute([':id' => $id]);
            $cuenta['cobros'] = $cobros->fetchAll();
            echo json_encode($cuenta);
        } catch (Exception $e) {
            jsonResponse(['error' => true, 'message' => $e->getMessage()], 500);
        }
        break;

    case 'registrar_cobro':
        $d         = json_decode(file_get_contents('php://input'), true);
        $cuenta_id = intval($d['cuenta_id'] ?? 0);
        $monto     = floatval($d['monto'] ?? 0);
        if (!$cuenta_id || $monto <= 0) jsonResponse(['error' => true, 'message' => 'Datos inválidos'], 400);
        $cpc = $db->prepare("SELECT * FROM cuentas_por_cobrar WHERE id = :id");
        $cpc->execute([':id' => $cuenta_id]);
        $cuenta = $cpc->fetch();
        if (!$cuenta) jsonResponse(['error' => true, 'message' => 'Cuenta no encontrada'], 404);
        if ($monto > floatval($cuenta['monto_pendiente'])) {
            jsonResponse(['error' => true, 'message' => 'El monto excede el saldo pendiente'], 400);
        }
        $db->beginTransaction();
        try {
            $db->prepare("
                INSERT INTO cobros_cliente (cuenta_id, monto, metodo_pago, referencia, usuario_id, notas)
                VALUES (:cid, :m, :mp, :ref, :uid, :notas)
            ")->execute([
                ':cid'   => $cuenta_id,
                ':m'     => $monto,
                ':mp'    => $d['metodo_pago'] ?? 'efectivo',
                ':ref'   => trim($d['referencia'] ?? ''),
                ':uid'   => sesionId(),
                ':notas' => trim($d['notas'] ?? ''),
            ]);
            $nuevo_pagado    = floatval($cuenta['monto_pagado']) + $monto;
            $nuevo_pendiente = floatval($cuenta['monto_total'])  - $nuevo_pagado;
            $nuevo_estado    = $nuevo_pendiente <= 0.001 ? 'pagado' : 'parcial';
            $db->prepare("
                UPDATE cuentas_por_cobrar
                SET monto_pagado = :mp, monto_pendiente = :mpend, estado = :est
                WHERE id = :id
            ")->execute([':mp' => $nuevo_pagado, ':mpend' => max(0, $nuevo_pendiente), ':est' => $nuevo_estado, ':id' => $cuenta_id]);
            $db->commit();
            jsonResponse(['error' => false, 'message' => 'Cobro registrado correctamente', 'estado' => $nuevo_estado]);
        } catch (Exception $e) {
            $db->rollBack();
            jsonResponse(['error' => true, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
        break;

    case 'cuenta_cobrar_crear':
        $d          = json_decode(file_get_contents('php://input'), true);
        $cliente_id = intval($d['cliente_id'] ?? 0);
        $monto      = floatval($d['monto_total'] ?? 0);
        if (!$cliente_id || $monto <= 0) jsonResponse(['error' => true, 'message' => 'Cliente y monto son requeridos'], 400);
        try {
            $db->prepare("
                INSERT INTO cuentas_por_cobrar
                    (cliente_id, venta_id, numero_doc, monto_total, monto_pendiente, estado, fecha_vencimiento, notas)
                VALUES (:cid, :vid, :doc, :mt, :mp, 'pendiente', :fv, :notas)
            ")->execute([
                ':cid'   => $cliente_id,
                ':vid'   => intval($d['venta_id'] ?? 0) ?: null,
                ':doc'   => trim($d['numero_doc'] ?? ''),
                ':mt'    => $monto,
                ':mp'    => $monto,
                ':fv'    => $d['fecha_vencimiento'] ?: null,
                ':notas' => trim($d['notas'] ?? ''),
            ]);
            jsonResponse(['error' => false, 'message' => 'Cuenta por cobrar registrada']);
        } catch (Exception $e) {
            jsonResponse(['error' => true, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
        break;

    case 'clientes_lista':
        try {
            $stmt = $db->query("SELECT id, nombres, apellidos, dni FROM clientes WHERE activo = TRUE AND id != 1 ORDER BY nombres ASC");
            echo json_encode($stmt->fetchAll());
        } catch (Exception $e) {
            jsonResponse(['error' => true, 'message' => $e->getMessage()], 500);
        }
        break;

    // ----------------------------------------------------------------
    // PROVEEDORES (para selectores)
    // ----------------------------------------------------------------
    case 'proveedores':
        $stmt = $db->query("SELECT id, razon_social, ruc FROM proveedores WHERE activo = TRUE ORDER BY razon_social ASC");
        echo json_encode($stmt->fetchAll());
        break;

    case 'productos_buscar':
        $q    = trim($_GET['q'] ?? '');
        $stmt = $db->prepare("
            SELECT id, codigo, codigo_barras, nombre, unidad, precio_compra, precio_venta, stock,
                   fecha_vencimiento, laboratorio, presentacion, requiere_receta
            FROM productos
            WHERE activo = TRUE AND (nombre ILIKE :q OR codigo ILIKE :q OR codigo_barras ILIKE :q)
            ORDER BY nombre ASC LIMIT 20
        ");
        $stmt->execute([':q' => "%{$q}%"]);
        echo json_encode($stmt->fetchAll());
        break;

    // ----------------------------------------------------------------
    // ACTUALIZAR INFORMACION DE MEDICAMENTO (desde Nueva Orden de Compra)
    // Edita directamente el producto en inventario. La fecha de vencimiento
    // solo se reemplaza si llega una fecha no vacia (vacio = no tocar, para
    // evitar borrados accidentales); laboratorio/presentacion/requiere_receta
    // se guardan siempre tal cual se envian.
    // ----------------------------------------------------------------
    case 'producto_actualizar_info':
        requireApiAuth(['admin', 'gerente']);
        $d          = json_decode(file_get_contents('php://input'), true);
        $productoId = intval($d['producto_id'] ?? 0);
        if (!$productoId) {
            jsonResponse(['error' => true, 'message' => 'Producto no válido'], 400);
        }

        $fechaVenc = trim($d['fecha_vencimiento'] ?? '');
        if ($fechaVenc !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaVenc)) {
            jsonResponse(['error' => true, 'message' => 'Fecha de vencimiento no válida'], 400);
        }

        $params = [
            ':id'      => $productoId,
            ':lab'     => trim($d['laboratorio'] ?? '') ?: null,
            ':pres'    => trim($d['presentacion'] ?? '') ?: null,
            ':receta'  => !empty($d['requiere_receta']),
        ];
        $setFecha = '';
        if ($fechaVenc !== '') {
            $setFecha = ', fecha_vencimiento = :fv';
            $params[':fv'] = $fechaVenc;
        }

        $stmt = $db->prepare("
            UPDATE productos
            SET laboratorio = :lab,
                presentacion = :pres,
                requiere_receta = :receta{$setFecha},
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id
        ");
        $stmt->execute($params);
        if ($stmt->rowCount() === 0) {
            jsonResponse(['error' => true, 'message' => 'Producto no encontrado'], 404);
        }
        jsonResponse(['error' => false, 'message' => 'Información del producto actualizada']);
        break;

    default:
        jsonResponse(['error' => true, 'message' => 'Acción no válida'], 404);
}
