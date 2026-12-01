<?php
require_once __DIR__ . '/config/db.php';
$pdo = conectarDb();

$usuario = $_SERVER['REQUEST_METHOD'] === 'POST' ? usuarioAutenticado($pdo) : null;
if (!$usuario) {
    header('Location: index.php');
    exit;
}

$usuarioId = (int)$usuario['id'];
$rol       = $usuario['rol'];
$accion    = $_POST['accion'] ?? '';

function bloquearOrden(PDO $pdo, int $ordenId): array {
    $stmt = $pdo->prepare('SELECT estado, tecnico_id FROM ordenes WHERE id = ? FOR UPDATE');
    $stmt->execute([$ordenId]);
    $orden = $stmt->fetch();
    if (!$orden) {
        throw new Exception('La orden no está disponible.');
    }
    return $orden;
}

try {
    // 1. COORDINADOR: Registrar nueva orden en mostrador (2.3) + Alta automática de cliente
    if ($accion === 'crear_orden' && $rol === 'coordinador') {
        $nombre   = trim($_POST['nombre'] ?? '');
        $telefono = trim($_POST['telefono'] ?? '');
        $correo   = trim($_POST['correo'] ?? '');
        $tipo     = $_POST['tipo_equipo'] ?? 'Otro';
        $modelo   = trim($_POST['marca_modelo'] ?? '');
        $falla    = trim($_POST['falla_reportada'] ?? '');

        if (!$nombre || !$telefono || !$correo || !$modelo || !$falla) {
            throw new Exception('Todos los campos obligatorios deben completarse.');
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, rol FROM usuarios WHERE correo = ? LIMIT 1");
        $stmt->execute([$correo]);
        $cliente = $stmt->fetch();

        if ($cliente) {
            if ($cliente['rol'] !== 'cliente') {
                throw new Exception('Ese correo pertenece a una cuenta del personal. Indique el correo del cliente.');
            }
            $clienteId = (int)$cliente['id'];
            $notaCliente = "Cliente existente vinculado.";
        } else {
            $stmtIns = $pdo->prepare("INSERT INTO usuarios (nombre, telefono, correo, password_hash, rol) VALUES (?, ?, ?, SHA2('123456', 256), 'cliente')");
            $stmtIns->execute([$nombre, $telefono, $correo]);
            $clienteId = (int)$pdo->lastInsertId();
            $notaCliente = "Cuenta Cliente generada automáticamente.";
        }

        $folioProvisional = bin2hex(random_bytes(10));
        $stmtOrd = $pdo->prepare("INSERT INTO ordenes (folio, cliente_id, tipo_equipo, marca_modelo, falla_reportada, estado) VALUES (?, ?, ?, ?, ?, 'Recibida')");
        $stmtOrd->execute([$folioProvisional, $clienteId, $tipo, $modelo, $falla]);
        $ordenId = (int)$pdo->lastInsertId();

        $folio = sprintf('PS-%s-%04d', date('ym'), $ordenId);
        $pdo->prepare("UPDATE ordenes SET folio = ? WHERE id = ?")->execute([$folio, $ordenId]);

        registrarBitacora($pdo, $ordenId, $usuarioId, 'Recepción en mostrador', "Equipo recibido en mostrador. $notaCliente");
        $pdo->commit();

        $avisoClave = $cliente ? '' : ' Clave inicial: 123456.';
        $_SESSION['flash'] = "Orden $folio registrada correctamente. $notaCliente$avisoClave";
        header("Location: panel.php?vista=detalle&id=$ordenId");
        exit;
    }

    // 2. COORDINADOR: Actualizar orden, entregar o cancelar (3.0)
    if ($accion === 'actualizar_orden' && $rol === 'coordinador') {
        $ordenId    = (int)($_POST['orden_id'] ?? 0);
        $subaccion  = $_POST['subaccion'] ?? 'guardar';
        $comentario = trim($_POST['comentario'] ?? '');
        $motivo     = trim($_POST['motivo_cancelacion'] ?? '');

        $pdo->beginTransaction();
        $orden = bloquearOrden($pdo, $ordenId);
        if ($subaccion === 'comentar') {
            if ($comentario === '') {
                throw new Exception('Escribe un comentario para añadirlo a la bitácora.');
            }
            registrarBitacora($pdo, $ordenId, $usuarioId, 'Comentario de coordinación', "Nota: $comentario");
            $mensaje = 'Comentario guardado en la bitácora.';
        } elseif (ordenEstaCerrada($orden['estado'])) {
            throw new Exception('La orden está cerrada. Puedes añadir un comentario desde su detalle.');
        } elseif ($subaccion === 'cancelar') {
            if ($motivo === '') {
                throw new Exception('RF-08 / RNF-02: Debe indicar un motivo obligatorio para cancelar la orden.');
            }
            $stmt = $pdo->prepare("UPDATE ordenes SET estado = 'Cancelada', motivo_cancelacion = ? WHERE id = ?");
            $stmt->execute([$motivo, $ordenId]);
            registrarBitacora($pdo, $ordenId, $usuarioId, 'Orden cancelada', "Motivo: $motivo");
            $mensaje = 'La orden fue cancelada y registrada en bitácora.';
        } elseif ($subaccion === 'entregar') {
            if ($orden['estado'] !== 'Lista para entrega') {
                throw new Exception('Para entregar el equipo, la orden debe estar en Lista para entrega.');
            }
            $stmt = $pdo->prepare("UPDATE ordenes SET estado = 'Entregada', fecha_entrega = NOW() WHERE id = ?");
            $stmt->execute([$ordenId]);
            registrarBitacora($pdo, $ordenId, $usuarioId, 'Entrega en mostrador', 'Equipo retirado físicamente por el cliente en local.');
            $mensaje = 'Orden marcada como Entregada en mostrador.';
        } elseif ($subaccion === 'guardar') {
            $tecnicoId = !empty($_POST['tecnico_id']) ? (int)$_POST['tecnico_id'] : null;
            $estado = $_POST['estado'] ?? $orden['estado'];
            if (!in_array($estado, ESTADOS_ORDEN_ABIERTA, true)) {
                throw new Exception('Selecciona un estado válido para una orden abierta.');
            }
            if ($tecnicoId !== null) {
                $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE id = ? AND rol = 'tecnico' AND activo = 1 FOR UPDATE");
                $stmt->execute([$tecnicoId]);
                if (!$stmt->fetchColumn()) {
                    throw new Exception('Selecciona un técnico activo.');
                }
            }
            if ($tecnicoId && $estado === 'Recibida') {
                $estado = 'Asignada';
            }
            $stmt = $pdo->prepare("UPDATE ordenes SET tecnico_id = ?, estado = ? WHERE id = ?");
            $stmt->execute([$tecnicoId, $estado, $ordenId]);
            $detalle = "Estado actualizado a '$estado'." . ($comentario ? " Nota: $comentario" : '');
            registrarBitacora($pdo, $ordenId, $usuarioId, 'Actualización de coordinación', $detalle);
            $mensaje = 'Cambios de coordinación guardados.';
        } else {
            throw new Exception('La acción de la orden no está disponible.');
        }

        $pdo->commit();
        $_SESSION['flash'] = $mensaje;
        header("Location: panel.php?vista=detalle&id=$ordenId");
        exit;
    }

    // 3. TÉCNICO: Guardar intervención técnica (2.4 - RF-06)
    if ($accion === 'guardar_intervencion' && $rol === 'tecnico') {
        $ordenId     = (int)($_POST['orden_id'] ?? 0);
        $estado      = $_POST['estado'] ?? 'En reparación';
        $diagnostico = trim($_POST['diagnostico'] ?? '');
        $repuesto    = trim($_POST['repuesto'] ?? 'Ninguno') ?: 'Ninguno';
        $tiempo      = max(5, (int)($_POST['tiempo_minutos'] ?? 30));

        if ($diagnostico === '') {
            throw new Exception('Debe describir el diagnóstico y trabajo realizado.');
        }
        if (!in_array($estado, ESTADOS_INTERVENCION, true)) {
            throw new Exception('Selecciona un estado técnico válido.');
        }

        $pdo->beginTransaction();
        $orden = bloquearOrden($pdo, $ordenId);
        if ((int)$orden['tecnico_id'] !== $usuarioId || ordenEstaCerrada($orden['estado'])) {
            throw new Exception('La orden debe estar abierta y asignada a tu cuenta.');
        }

        $stmt = $pdo->prepare("INSERT INTO intervenciones (orden_id, tecnico_id, diagnostico, repuesto, tiempo_minutos) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$ordenId, $usuarioId, $diagnostico, $repuesto, $tiempo]);

        $pdo->prepare("UPDATE ordenes SET estado = ? WHERE id = ?")->execute([$estado, $ordenId]);
        registrarBitacora($pdo, $ordenId, $usuarioId, "Intervención técnica ($estado)", "$diagnostico (Repuesto: $repuesto | Tiempo: {$tiempo} min)");
        $pdo->commit();

        $_SESSION['flash'] = 'Intervención técnica registrada correctamente.';
        header("Location: panel.php?vista=cola_tecnico&orden_id=$ordenId");
        exit;
    }

    // 4. ADMINISTRADOR: Alta o activación/desactivación de personal (2.5)
    if ($accion === 'crear_usuario' && $rol === 'admin') {
        $nombre   = trim($_POST['nombre'] ?? '');
        $correo   = trim($_POST['correo'] ?? '');
        $rolNuevo = $_POST['rol_nuevo'] ?? 'tecnico';

        if (!in_array($rolNuevo, ['coordinador', 'tecnico', 'admin'], true)) {
            throw new Exception('El administrador solo gestiona cuentas internas del personal.');
        }

        $stmt = $pdo->prepare("INSERT INTO usuarios (nombre, correo, password_hash, rol, activo) VALUES (?, ?, SHA2('123456', 256), ?, 1)");
        $stmt->execute([$nombre, $correo, $rolNuevo]);

        $_SESSION['flash'] = "Usuario interno $nombre creado con clave inicial 123456.";
        header('Location: panel.php?vista=usuarios');
        exit;
    }

    if ($accion === 'toggle_usuario' && $rol === 'admin') {
        $targetId = (int)($_POST['target_id'] ?? 0);
        $activo = $_POST['activo'] ?? null;
        if ($targetId === $usuarioId) {
            throw new Exception('No puede desactivar su propia cuenta de administrador.');
        }
        if (!in_array($activo, ['0', '1'], true)) {
            throw new Exception('Selecciona un estado válido para la cuenta.');
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE id = ? AND rol != 'cliente' FOR UPDATE");
        $stmt->execute([$targetId]);
        if (!$stmt->fetchColumn()) {
            throw new Exception('La cuenta del personal no está disponible.');
        }
        $pdo->prepare('UPDATE usuarios SET activo = ? WHERE id = ?')->execute([(int)$activo, $targetId]);
        if ($activo === '0') {
            cambiarVersionSesion($targetId);
        }
        $pdo->commit();
        $_SESSION['flash'] = 'Estado del miembro del personal actualizado.';
        header('Location: panel.php?vista=usuarios');
        exit;
    }

} catch (Exception $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['flash_error'] = $ex->getMessage();
    $referer = $_SERVER['HTTP_REFERER'] ?? 'panel.php';
    header("Location: $referer");
    exit;
}
