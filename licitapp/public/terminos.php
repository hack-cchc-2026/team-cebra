<?php
require __DIR__ . '/../config/legal.php';

$razon = e(datoLegal('SITIO_RAZON_SOCIAL'));
$correo = e(env('SITIO_CORREO', 'hola@licitador.app'));
paginaLegal('terminos', 'Términos de servicio', 'Condiciones de uso de Licitador.app: cuentas, datos de Mercado Público, responsabilidades y término del servicio.', '1 de diciembre de 2026', [
    'Quiénes somos' => ["Licitador.app es un servicio de $razon, RUT " . e(datoLegal('SITIO_RUT')) . ', con domicilio en ' . e(datoLegal('SITIO_DOMICILIO')) . ". Al crear una cuenta o usar el servicio aceptas estos términos."],
    'El servicio' => ['Licitador.app reúne información pública de licitaciones y Compras Ágiles publicada por la Dirección ChileCompra en Mercado Público, la filtra según el perfil de tu empresa y entrega herramientas de seguimiento y análisis.',
        'No somos un servicio oficial de ChileCompra. La información puede tener demoras o errores de origen: antes de ofertar, revisa siempre las bases y los antecedentes oficiales en Mercado Público.'],
    'Cuentas y usuarios' => ['La cuenta pertenece a la empresa que la crea. Sus administradores invitan usuarios y son responsables de su uso. Cada persona debe guardar su contraseña y avisarnos si sospecha un acceso indebido.',
        'Podemos revisar los registros nuevos antes de habilitarlos y suspender cuentas que incumplan estos términos.'],
    'Puntajes y análisis' => ['El puntaje de afinidad mide qué tan bien calza una oportunidad con el perfil de tu empresa; no es la probabilidad de adjudicarte un proceso. Los análisis de mercado y de precios son referencias históricas. Las decisiones de postular y ofertar son tuyas.'],
    'Uso aceptable' => ['No puedes usar el servicio para fines ilícitos, intentar acceder a datos de otras empresas, sobrecargar la plataforma ni extraer masivamente su contenido por medios automatizados distintos de la conexión que ofrecemos.'],
    'Integraciones' => ['Si conectas Licitador.app con herramientas de terceros, como Claude, cada conexión usa los permisos que elijas y solo accede a los datos de tu empresa. El uso de esas herramientas se rige además por sus propios términos.'],
    'Acceso, condiciones y término' => ['El acceso a Licitador.app es por invitación. Las condiciones comerciales, si las hay, se acuerdan por escrito con cada empresa antes de cualquier cobro. Puedes dejar de usar el servicio cuando quieras; a tu solicitud eliminaremos los datos de tu empresa, salvo lo que debamos conservar por ley.'],
    'Responsabilidad' => ['Hacemos lo razonable para que el servicio esté disponible y los datos sean correctos, pero no garantizamos que estén libres de errores ni respondemos por decisiones tomadas a partir de ellos.'],
    'Cambios y contacto' => ["Podemos actualizar estos términos y avisaremos los cambios relevantes. Consultas: <a href=\"mailto:$correo\">$correo</a>."],
]);
