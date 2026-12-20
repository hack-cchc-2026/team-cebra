<?php
require __DIR__ . '/../config/legal.php';

$razon = e(datoLegal('SITIO_RAZON_SOCIAL'));
$correo = e(env('SITIO_CORREO', 'hola@licitador.app'));
paginaLegal('privacidad', 'Política de privacidad', 'Qué datos personales trata Licitador.app, para qué, por cuánto tiempo y cómo ejercer tus derechos (Ley 21.719).', '1 de diciembre de 2026', [
    'Responsable' => ["El responsable del tratamiento es $razon, RUT " . e(datoLegal('SITIO_RUT')) . ', con domicilio en ' . e(datoLegal('SITIO_DOMICILIO')) . ". Contacto para temas de datos personales: <a href=\"mailto:$correo\">$correo</a>."],
    'Qué datos tratamos' => ['De quienes usan la aplicación: nombre, correo, empresa, rol, contraseña (guardada cifrada de forma irreversible) y registros de uso y seguridad, como fecha de acceso y dirección IP.',
        'De quienes nos escriben desde el sitio: nombre, empresa, correo, teléfono opcional, rubro y el mensaje.',
        'De quienes se suscriben al boletín: el correo, el rubro si lo indican, la página y la campaña desde la que se suscribieron, y las fechas de suscripción, confirmación y baja.',
        'De quienes visitan el sitio: estadísticas de visitas agregadas y anónimas (páginas vistas, origen de la visita, tipo de dispositivo), medidas sin cookies y sin identificarte.',
        'La información de licitaciones, compradores y proveedores proviene de fuentes públicas de la Dirección ChileCompra.'],
    'Para qué los usamos' => ['Para prestar el servicio, autenticar a los usuarios, enviar las alertas que configures, enviar el boletín a quienes lo confirmaron, responder solicitudes de contacto, saber qué contenidos del sitio son útiles, prevenir abusos y mejorar la plataforma. No vendemos datos personales ni los usamos para publicidad de terceros.'],
    'Base de licitud' => ['La ejecución del contrato de servicio con tu empresa, tu consentimiento al registrarte, escribirnos o confirmar tu suscripción al boletín (que puedes retirar cuando quieras con el enlace de baja de cada correo), y nuestro interés legítimo en la seguridad del servicio y en medir de forma anónima el uso del sitio.'],
    'Con quién los compartimos' => ['Con proveedores que nos ayudan a operar, como hosting, envío de correos y medición anónima de visitas, bajo deber de confidencialidad, y con autoridades cuando la ley lo exija. Si conectas una integración, como Claude, esa herramienta recibe los datos de tu empresa que tu conexión permita consultar.'],
    'Cuánto tiempo' => ['Mientras tu empresa tenga una cuenta activa. Los contactos del sitio se conservan para responderte y dar seguimiento a tu solicitud; puedes pedir su eliminación en cualquier momento. Los datos del boletín se conservan mientras estés suscrito; al darte de baja solo guardamos el correo y la fecha de baja, para no volver a escribirte. Los registros de seguridad se conservan por el plazo necesario para investigar incidentes.'],
    'Tus derechos' => ["Puedes pedir acceso, rectificación, supresión, oposición, portabilidad y bloqueo de tus datos escribiendo a <a href=\"mailto:$correo\">$correo</a>. Responderemos dentro de los plazos de la Ley 21.719, y también puedes reclamar ante la Agencia de Protección de Datos Personales."],
    'Seguridad y cookies' => ['Usamos conexiones cifradas, contraseñas guardadas con hash y datos aislados por empresa. El sitio no usa cookies de seguimiento ni publicidad: las estadísticas de visitas se miden sin cookies. La aplicación usa solo la cookie necesaria para mantener tu sesión.'],
]);
