<?php
/**
 * Aventaris — procesador del formulario de cotización
 *
 * Recibe el POST del formulario de index.html, valida los datos y los
 * envía por correo. Responde en JSON si la petición viene por fetch (JS)
 * o redirige de vuelta a index.html si el navegador no tiene JS.
 */

declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

// ===================== CONFIGURACIÓN =====================
const DESTINATARIOS = [
    'fmonje@aventaris.cl',
    'BCASTRO@AVENTARIS.CL',
    'contacto@aventaris.cl',
];
const ASUNTO       = 'Nueva solicitud de cotización - Sitio web Aventaris';
const ESPERA_SEG   = 30;                      // tiempo mínimo entre envíos por visitante
const SMTP_PORT    = 587;
// =========================================================

date_default_timezone_set('America/Santiago');
session_start();

function es_ajax(): bool
{
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
}

function responder(bool $ok, string $mensaje, int $codigo = 200): void
{
    if (es_ajax()) {
        http_response_code($codigo);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'mensaje' => $mensaje], JSON_UNESCAPED_UNICODE);
    } else {
        header('Location: index.html?estado=' . ($ok ? 'ok' : 'error') . '#cotizar', true, 303);
    }
    exit;
}

/** Limpia un campo de una línea (sin saltos para evitar inyección de cabeceras). */
function campo(string $clave, int $max): string
{
    $entrada = $_POST[$clave] ?? '';
    $valor = is_string($entrada) ? trim($entrada) : '';
    $valor = preg_replace('/[\r\n\t]+/', ' ', $valor) ?? '';
    return limitar_texto($valor, $max);
}

/** Limpia un campo de texto largo (permite saltos de línea). */
function campo_largo(string $clave, int $max): string
{
    $entrada = $_POST[$clave] ?? '';
    $valor = is_string($entrada) ? trim($entrada) : '';
    $valor = str_replace(["\r\n", "\r"], "\n", $valor);
    return limitar_texto($valor, $max);
}

function limitar_texto(string $valor, int $max): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($valor, 0, $max);
    }

    $caracteres = preg_split('//u', $valor, -1, PREG_SPLIT_NO_EMPTY);
    return $caracteres === false
        ? substr($valor, 0, $max)
        : implode('', array_slice($caracteres, 0, $max));
}

function longitud_texto(string $valor): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($valor);
    }

    $longitud = preg_match_all('/./us', $valor);
    return $longitud === false ? strlen($valor) : $longitud;
}

// --- Solo se aceptan envíos POST; una visita directa vuelve a la landing ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.html', true, 302);
    exit;
}

// --- Anti-spam 1: campo trampa. Si viene lleno, es un bot: fingimos éxito y no enviamos ---
if (!empty($_POST['sitio_web'])) {
    responder(true, '¡Solicitud enviada con éxito! Te contactaremos en breve.');
}

// --- Anti-spam 2: límite de frecuencia por sesión ---
$ultimo = $_SESSION['ultimo_envio'] ?? 0;
if (time() - $ultimo < ESPERA_SEG) {
    responder(false, 'Ya recibimos una solicitud hace un momento. Espera unos segundos antes de enviar otra.', 429);
}

// --- Datos del formulario ---
$nombre      = campo('nombre', 100);
$telefono    = campo('telefono', 20);
$origen      = campo('origen', 200);
$destino     = campo('destino', 200);
$descripcion = campo_largo('descripcion', 2000);
$servicio    = campo('servicio', 60);

const SERVICIOS = [
    'Transporte de pasajeros',
    'Servicio de turismo',
    'Transporte de carga',
    'Asesoría en licitaciones',
];

// --- Validación ---
$errores = [];
if (longitud_texto($nombre) < 2)                         $errores[] = 'nombre';
$digitosTelefono = preg_replace('/\D/', '', $telefono) ?? '';
if (
    !preg_match('/^[0-9+\s().-]{8,20}$/', $telefono)
    || strlen($digitosTelefono) < 8
    || strlen($digitosTelefono) > 15
)                                                       $errores[] = 'teléfono';
if (longitud_texto($origen) < 3)                         $errores[] = 'origen';
if (!in_array($servicio, SERVICIOS, true))               $errores[] = 'tipo de servicio';
if (longitud_texto($descripcion) < 3)                    $errores[] = 'detalle de la solicitud';

if ($errores) {
    responder(false, 'Revisa estos campos: ' . implode(', ', $errores) . '.', 422);
}

$configuracionPrivada = dirname(__DIR__) . '/aventaris-mail-config.php';
if (!is_file($configuracionPrivada)) {
    error_log('No se encontró la configuración SMTP privada fuera de public_html.');
    responder(false, 'El envío de cotizaciones no está disponible en este momento. Escríbenos por WhatsApp o llámanos al +56 9 7900 8964.', 500);
}

$configuracion = require $configuracionPrivada;
if (
    !is_array($configuracion)
    || !isset($configuracion['username'], $configuracion['password'])
    || !is_string($configuracion['username'])
    || !is_string($configuracion['password'])
    || trim($configuracion['username']) === ''
    || $configuracion['password'] === ''
) {
    error_log('La configuración SMTP privada de Zoho no contiene credenciales válidas.');
    responder(false, 'El envío de cotizaciones no está disponible en este momento. Escríbenos por WhatsApp o llámanos al +56 9 7900 8964.', 500);
}
$smtpUsuario = trim($configuracion['username']);
$smtpClave = $configuracion['password'];
$smtpHost = isset($configuracion['host']) && is_string($configuracion['host']) && trim($configuracion['host']) !== ''
    ? trim($configuracion['host'])
    : 'smtp.zoho.com';

$autoload = __DIR__ . '/vendor/autoload.php';
if (!is_file($autoload)) {
    error_log('No se encontró vendor/autoload.php; instala las dependencias de Composer.');
    responder(false, 'El envío de cotizaciones no está disponible en este momento. Escríbenos por WhatsApp o llámanos al +56 9 7900 8964.', 500);
}

require_once $autoload;

// --- Armado del correo ---
$cuerpo = "Nueva solicitud de cotización desde el sitio web\n"
        . "==================================================\n\n"
        . "Nombre:     {$nombre}\n"
        . "Teléfono:   {$telefono}\n"
        . "Servicio:   {$servicio}\n"
        . "Origen:     {$origen}\n"
        . 'Destino:    ' . ($destino !== '' ? $destino : '(no indicado)') . "\n\n"
        . "Detalle:\n{$descripcion}\n\n"
        . "--------------------------------------------------\n"
        . 'Fecha: ' . date('d-m-Y H:i') . "\n"
        . 'IP:    ' . ($_SERVER['REMOTE_ADDR'] ?? 'desconocida') . "\n";

try {
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host       = $smtpHost;
    $mail->SMTPAuth   = true;
    $mail->Username   = $smtpUsuario;
    $mail->Password   = $smtpClave;
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = SMTP_PORT;
    $mail->CharSet    = 'UTF-8';
    $mail->setFrom($smtpUsuario, 'Aventaris Web');
    foreach (DESTINATARIOS as $destinatario) {
        $mail->addAddress($destinatario);
    }
    $mail->Subject = ASUNTO;
    $mail->Body    = $cuerpo;
    $mail->isHTML(false);
    $mail->send();

    $_SESSION['ultimo_envio'] = time();
    responder(true, '¡Solicitud enviada con éxito! El equipo de Aventaris se comunicará contigo en breve.');
} catch (PHPMailerException $error) {
    error_log('No se pudo enviar la cotización por SMTP de Zoho: ' . $error->getMessage());
    responder(false, 'No pudimos enviar tu solicitud. Escríbenos por WhatsApp o llámanos al +56 9 7900 8964.', 500);
}