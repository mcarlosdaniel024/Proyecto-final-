<?php
ini_set('session.cache_limiter', 'public');
session_cache_limiter(false);
session_start();

ini_set('display_errors', 1);
error_reporting(E_ALL);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

echo "DEBUG: --- PROCESAR.PHP INICIO ---<br>";

require_once '../includes/db-connect.php'; 

if (!isset($conn) || $conn === null) {
    echo "DEBUG: ERROR CRÍTICO: La variable \$conn no está definida o es NULL después de incluir db-connect.php.<br>";
    $_SESSION['error'] = "Error grave de conexión a la base de datos.";
    header("Location: index.php");
    exit();
}
echo "DEBUG: \$conn existe y no es NULL. Conexión establecida.<br>";

require_once '../includes/functions.php';

try {
    if (empty($_POST['codigo'])) {
        echo "DEBUG: El código POST está vacío.<br>";
        throw new Exception("Debe ingresar un código válido.");
    }

    $codigo_ingresado = trim($_POST['codigo']);
    echo "DEBUG: Código ingresado: " . htmlspecialchars($codigo_ingresado) . "<br>";

    $registro_encontrado = null;
    $tipo_persona_identificada = null;
    $id_en_tabla_principal = null;

    echo "DEBUG: Intentando buscar en USUARIOS...<br>";
    $stmt_user = $conn->prepare("
        SELECT id, nombre, apellido, codigo
        FROM usuarios
        WHERE codigo = ? LIMIT 1
    ");
    $stmt_user->bind_param("s", $codigo_ingresado);
    $stmt_user->execute();
    $result_user = $stmt_user->get_result();

    if ($result_user->num_rows > 0) {
        $user_data = $result_user->fetch_assoc();
        $tipo_persona_identificada = 'usuario';
        $id_en_tabla_principal = $user_data['id'];
        echo "DEBUG: Usuario encontrado: " . $user_data['nombre'] . " (ID: " . $user_data['id'] . ")<br>";

        $stmt_ra_user = $conn->prepare("
            SELECT id, fecha_hora_entrada, codigo_usado
            FROM registros_acceso
            WHERE usuario_id = ? AND fecha_hora_salida IS NULL
            ORDER BY fecha_hora_entrada DESC LIMIT 1
        ");
        $stmt_ra_user->bind_param("i", $id_en_tabla_principal);
        $stmt_ra_user->execute();
        $result_ra_user = $stmt_ra_user->get_result();

        if ($result_ra_user->num_rows === 0) {
            echo "DEBUG: No se encontró RA pendiente para usuario.<br>";
            throw new Exception("No se encontró registro de entrada pendiente para el usuario con código: " . htmlspecialchars($codigo_ingresado));
        }

        $registro_encontrado = $result_ra_user->fetch_assoc();
        $registro_encontrado['user_nombre'] = $user_data['nombre'];
        $registro_encontrado['user_apellido'] = $user_data['apellido'];
        $registro_encontrado['user_codigo'] = $user_data['codigo'];
        $registro_encontrado['usuario_id'] = $user_data['id'];
        echo "DEBUG: Registro de acceso de usuario encontrado: " . json_encode($registro_encontrado) . "<br>";

    } else {
        echo "DEBUG: Usuario no encontrado, intentando buscar en VISITANTES...<br>";
        $stmt_visitor = $conn->prepare("
            SELECT id, documento, codigo, motivo_visita, fecha_visita, hora_entrada, hora_salida
            FROM visitantes
            WHERE codigo = ? OR documento = ? LIMIT 1
        ");
        $stmt_visitor->bind_param("ss", $codigo_ingresado, $codigo_ingresado);
        $stmt_visitor->execute();
        $result_visitor = $stmt_visitor->get_result();

        if ($result_visitor->num_rows > 0) {
            $visitor_data = $result_visitor->fetch_assoc();
            $tipo_persona_identificada = 'visitante';
            $id_en_tabla_principal = $visitor_data['id'];
            echo "DEBUG: Visitante encontrado: Documento: " . $visitor_data['documento'] . " (ID: " . $visitor_data['id'] . ")<br>";

            if (!empty($visitor_data['hora_entrada']) && empty($visitor_data['hora_salida'])) {
                $registro_encontrado = $visitor_data;
                $registro_encontrado['codigo_usado'] = $codigo_ingresado;
                echo "DEBUG: Registro de entrada de visitante pendiente. Datos: " . json_encode($registro_encontrado) . "<br>";
            } else {
                echo "DEBUG: Visitante encontrado pero sin entrada pendiente o ya registró salida.<br>";
                throw new Exception("No se encontró registro de entrada pendiente para el visitante con código: " . htmlspecialchars($codigo_ingresado) . ". Quizás ya registró su salida.");
            }
        } else {
            echo "DEBUG: Código no reconocido ni como usuario ni como visitante.<br>";
            throw new Exception("Código no reconocido. Por favor, verifique el código ingresado: " . htmlspecialchars($codigo_ingresado));
        }
    }

    if (empty($registro_encontrado)) {
        echo "DEBUG: Error crítico: registro_encontrado está vacío después de las búsquedas.<br>";
        throw new Exception("Error inesperado: No se pudo obtener la información del registro de entrada.");
    }

    echo "DEBUG: Iniciando transacción para registro de salida. Tipo: " . $tipo_persona_identificada . "<br>";
    $conn->begin_transaction();

    if ($tipo_persona_identificada === 'usuario') {
        echo "DEBUG: Actualizando registros_acceso para usuario ID: " . $registro_encontrado['id'] . "<br>";
        $update = $conn->prepare("
            UPDATE registros_acceso
            SET fecha_hora_salida = NOW(),
                tipo_acceso = 'salida'
            WHERE id = ?
        ");
        $update->bind_param("i", $registro_encontrado['id']);
        $update->execute();
    } elseif ($tipo_persona_identificada === 'visitante') {
        echo "DEBUG: Actualizando visitantes para visitante ID: " . $id_en_tabla_principal . "<br>";
        $update = $conn->prepare("
            UPDATE visitantes
            SET hora_salida = TIME(NOW())
            WHERE id = ?
        ");
        $update->bind_param("i", $id_en_tabla_principal);
        $update->execute();
    } else {
        echo "DEBUG: Tipo de persona no identificado al intentar registrar salida.<br>";
        throw new Exception("Tipo de persona no identificado correctamente para registrar la salida.");
    }

    $conn->commit();
    echo "DEBUG: Transacción completada. Intentando redireccionar a registro-exitoso.php<br>";

    $nombreCompleto = '';
    $motivo = '';
    $horaEntrada = '';
    $documento_info = null;

    if ($tipo_persona_identificada === 'usuario') {
        $nombreCompleto = $registro_encontrado['user_nombre'] . ' ' . $registro_encontrado['user_apellido'];
        $motivo = 'Acceso de usuario';
        $horaEntrada = date('H:i:s', strtotime($registro_encontrado['fecha_hora_entrada']));
        $documento_info = $registro_encontrado['user_codigo'];
    } elseif ($tipo_persona_identificada === 'visitante') {
        $nombreCompleto = "Visitante (Documento: " . ($registro_encontrado['documento'] ?? $registro_encontrado['codigo']) . ")";
        $motivo = $registro_encontrado['motivo_visita'] ?? 'Visita registrada';
        $horaEntrada = $registro_encontrado['hora_entrada'];
        $documento_info = $registro_encontrado['documento'] ?? $registro_encontrado['codigo'];
    }

    $_SESSION['registro_salida'] = [
        'nombre' => $nombreCompleto,
        'codigo' => $codigo_ingresado,
        'documento' => $documento_info,
        'motivo' => $motivo,
        'hora_entrada' => $horaEntrada,
        'hora_salida' => date('H:i:s'),
        'tipo' => $tipo_persona_identificada
    ];

    $_SESSION['mensaje_exito'] = "Salida registrada exitosamente.";

    header("Location: registro-exitoso.php");
    exit();

} catch (Exception $e) {
    if (isset($conn) && method_exists($conn, 'rollback')) {
        $conn->rollback();
        echo "DEBUG: Transacción revertida.<br>";
    }

    $_SESSION['error'] = $e->getMessage();
    echo "DEBUG: Error capturado: " . $e->getMessage() . "<br>";
    echo "DEBUG: Por favor, regresa al formulario de entrada para reintentar. El error fue: " . $e->getMessage() . "<br>";
    die("FIN DEPURACIÓN DE ERROR");
}

echo "DEBUG: El script ha terminado de ejecutarse (esto no debería verse si la redirección fue exitosa).<br>";
?>