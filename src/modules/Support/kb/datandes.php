<?php

declare(strict_types=1);

/**
 * Datandes: the starting knowledge base articles, loaded once with `php console.php support:kb-import`.
 * Each category and article has a fixed slug, so a second run skips what is already there. The button and field
 * names are the Spanish labels of the client area (src/locale/es_ES), so the steps match what the client sees.
 */

return [
    [
        'title' => 'Primeros pasos',
        'slug' => 'primeros-pasos',
        'description' => 'Entrar al área de clientes, recuperar la contraseña, sumar a tu equipo y pedir ayuda.',
        'articles' => [
            [
                'title' => 'Cómo entrar al área de clientes y recuperar tu contraseña',
                'slug' => 'entrar-y-recuperar-contrasena',
                'content' => <<<'MD'
El área de clientes de Datandes está en **https://clientes.datandes.cl**. Desde ahí ves tus servicios, tus facturas y tus tickets de soporte.

## Entrar

1. Abre https://clientes.datandes.cl.
2. Escribe el correo y la contraseña de tu cuenta.
3. Pulsa **Iniciar sesión**.

## Si olvidaste la contraseña

1. En la pantalla de inicio de sesión, pulsa **¿Olvidó su contraseña?**.
2. Escribe el correo de tu cuenta y pulsa **Restablecer la contraseña**.
3. Revisa tu correo (también la carpeta de spam). Te llega un enlace para elegir una contraseña nueva.
4. Abre el enlace y escribe la contraseña nueva.

Por seguridad, la pantalla no dice si el correo existe: si no te llega el mensaje en unos minutos, revisa que escribiste el mismo correo con el que te registraste o abre un ticket de soporte.
MD,
            ],
            [
                'title' => 'Dar acceso a otras personas de tu equipo',
                'slug' => 'invitar-usuarios',
                'content' => <<<'MD'
Puedes darle a otra persona su propio acceso a tu cuenta, con su propia contraseña. Así no necesitas compartir la tuya.

1. En el menú, entra a **Usuarios**.
2. Pulsa **Invitar usuario**.
3. Escribe su correo y marca en **Qué puede hacer este usuario** lo que podrá ver o hacer (por ejemplo, solo las facturas). **Acceso completo, como el titular** le da los mismos permisos que tú.
4. Pulsa **Enviar invitación**.

La persona recibe un enlace por correo y elige su nombre y su contraseña. Mientras no lo acepte, la verás en **Invitaciones pendientes**, donde puedes reenviarla o cancelarla.

Para cambiar lo que puede hacer alguien, usa **Cambiar permisos**. Para quitarle el acceso, usa **Eliminar**.
MD,
            ],
            [
                'title' => 'Cómo abrir un ticket de soporte',
                'slug' => 'abrir-ticket-de-soporte',
                'content' => <<<'MD'
Un ticket es la mejor forma de pedirnos ayuda: queda registrado y te respondemos por correo y en el área de clientes.

1. En el menú, entra a **Soporte**.
2. Pulsa **Abrir un ticket nuevo**.
3. Escribe el **Tema** y, en **Mensaje**, cuéntanos qué pasa: qué estabas haciendo, qué esperabas y qué ocurrió. Si es sobre un dominio o un correo en particular, inclúyelo.
4. Elige la **Urgencia** y pulsa **Enviar**.

**Nunca escribas contraseñas en el mensaje.** Si necesitamos entrar a tu sitio o servidor, usa el campo **Acceso al servidor (opcional)**: se guarda cifrado, solo lo ve el personal autorizado y se borra al cerrar el ticket.

Puedes seguir tus tickets en **Soporte** y responder desde ahí o directamente desde el correo que te enviamos.
MD,
            ],
        ],
    ],
    [
        'title' => 'Correo',
        'slug' => 'correo',
        'description' => 'Crear cuentas de correo, configurarlas en el celular o el computador, y usar el webmail.',
        'articles' => [
            [
                'title' => 'Crear una cuenta de correo',
                'slug' => 'crear-cuenta-de-correo',
                'content' => <<<'MD'
1. En el menú, entra a **Cuentas de alojamiento** (o a **Cuentas de correo**, si tu plan es solo de correo).
2. Abre la cuenta de tu dominio y ve a la pestaña **Correo**.
3. Pulsa **Crear cuenta de correo**.
4. Escribe el nombre de la dirección (lo que va antes de la @) y una contraseña. Con **Generar** te proponemos una segura. La contraseña debe tener al menos 10 caracteres, con minúsculas, mayúsculas, números y caracteres especiales.
5. Si quieres, ajusta el **Tamaño del buzón (MB)**. Tu plan define el máximo.
6. Pulsa **Crear**.

La cuenta queda lista de inmediato. Para recibir correo, tu dominio también debe tener los registros de correo: si la pestaña te muestra un aviso, sigue el artículo *Activar el correo de tu dominio*.
MD,
            ],
            [
                'title' => 'Configurar tu correo en el celular, Outlook o Apple Mail',
                'slug' => 'configurar-correo-en-aplicaciones',
                'content' => <<<'MD'
Los datos para configurar cualquier aplicación de correo están en tu cuenta:

1. Entra a **Cuentas de alojamiento** (o **Cuentas de correo**), abre tu cuenta y ve a la pestaña **Correo**.
2. En la fila de la dirección, abre el menú **Más acciones** (los tres puntos) y elige **Ajustes de aplicaciones de correo**.
3. Ahí ves el **Servidor**, el **Puerto**, la **Seguridad** y el **Nombre de usuario** para recibir y para enviar. Con **Copiar** los copias sin errores.

En la aplicación (Outlook, Apple Mail, Thunderbird, Gmail o la de tu celular), elige agregar una cuenta, busca la opción de configuración **manual** o **avanzada** y escribe esos datos. La contraseña es la del buzón.

Si la aplicación dice que la contraseña es incorrecta, revisa que el nombre de usuario sea la dirección completa (por ejemplo, nombre@tudominio.cl).
MD,
            ],
            [
                'title' => 'Leer tu correo desde el navegador (webmail)',
                'slug' => 'webmail',
                'content' => <<<'MD'
No necesitas instalar nada para leer tu correo: puedes usarlo desde el navegador.

1. Entra a **Cuentas de alojamiento** (o **Cuentas de correo**), abre tu cuenta y ve a la pestaña **Correo**.
2. En la fila de la dirección, pulsa **Webmail**.

Tu buzón se abre en una pestaña nueva.
MD,
            ],
            [
                'title' => 'Cambiar la contraseña, reenviar correos o activar una respuesta automática',
                'slug' => 'contrasena-reenvio-respuesta-automatica',
                'content' => <<<'MD'
Todo se hace desde la pestaña **Correo** de tu cuenta, en el menú **Más acciones** (los tres puntos) de cada dirección.

## Cambiar la contraseña

Elige **Cambiar contraseña**, escribe la nueva y guarda. Las aplicaciones de correo que tenían la contraseña antigua (celular, Outlook) te la van a pedir de nuevo.

## Reenviar los correos a otra dirección

Elige **Tamaño y reenvío** y, en **Reenviar a**, escribe una dirección por línea. Los correos siguen llegando al buzón y además se envían ahí.

## Respuesta automática (vacaciones, ausencias)

Elige **Respuesta automática**, marca **Enviar respuestas automáticas**, escribe el **Tema** y el **Mensaje** y, si quieres, las fechas **Desde** y **Hasta**. Para apagarla antes, usa **Quitar la respuesta automática**.

## Eliminar una cuenta

**Eliminar cuenta de correo** borra el buzón con todos sus mensajes. No se puede deshacer.
MD,
            ],
        ],
    ],
    [
        'title' => 'Dominios y DNS',
        'slug' => 'dominios-y-dns',
        'description' => 'Conectar tu dominio a Datandes para que funcionen tu sitio y tu correo.',
        'articles' => [
            [
                'title' => 'Activar el correo de tu dominio (registros DNS)',
                'slug' => 'activar-correo-registros-dns',
                'content' => <<<'MD'
Para que tus cuentas de correo reciban mensajes y los que envías no lleguen a spam, tu dominio necesita los registros de correo (MX, SPF, DKIM y DMARC). El área de clientes te los muestra y revisa si ya están publicados.

1. Entra a **Cuentas de alojamiento** (o **Cuentas de correo**) y abre tu cuenta.
2. Ve a la pestaña **Dominios** (en los planes solo de correo se llama **DNS de correo**).

Tienes dos caminos:

## Opción 1: apunta tu dominio a nuestros nameservers

Es lo más simple. En el sitio donde compraste el dominio (por ejemplo, NIC Chile), cambia los nameservers por los que te mostramos. Nosotros publicamos todos los registros por ti.

## Opción 2: mantén tu DNS y agrega los registros

Si tu DNS está en Cloudflare u otro proveedor, copia cada registro (**Tipo**, **Nombre**, **Valor** y, en el MX, **Prioridad**) con el botón **Copiar** y créalo igual en tu proveedor. El nombre "@" es el dominio mismo; algunos proveedores lo piden vacío o con el dominio completo.

## Revisar

Pulsa **Comprobar de nuevo**. Cuando todo esté bien verás: *Su dominio tiene todos los registros de correo. Su correo está listo.*

Los cambios de DNS pueden tardar hasta un día en verse en todas partes. Si después de eso falta algún registro, abre un ticket y lo revisamos contigo.
MD,
            ],
            [
                'title' => 'Apuntar tu dominio para que se vea tu sitio web',
                'slug' => 'apuntar-dominio-al-sitio',
                'content' => <<<'MD'
En la pestaña **Dominios** de tu cuenta de alojamiento revisamos si cada dominio de tu sitio llega a nuestro servidor y, si no, te decimos qué cambiar.

- Si usas nuestros nameservers (Opción 1 del artículo *Activar el correo de tu dominio*), no tienes que hacer nada más.
- Si tu DNS está en otro proveedor, el registro **A** del dominio debe apuntar a la IP que te mostramos en esa pestaña.
- Si usas Cloudflare con el proxy activo, Cloudflare oculta nuestro servidor: igual debes revisar que, dentro de Cloudflare, el registro A apunte a nuestra IP.

Después de cambiar algo, pulsa **Comprobar de nuevo**. Los cambios pueden tardar hasta un día en verse en todas partes.

El certificado de seguridad (el candado, https) se genera solo una vez que el dominio apunta a nuestro servidor. Si después de un día tu sitio todavía no abre con https, abre un ticket.
MD,
            ],
        ],
    ],
    [
        'title' => 'Sitio web y alojamiento',
        'slug' => 'sitio-web-y-alojamiento',
        'description' => 'El panel de control, las estadísticas y las copias de seguridad de tu sitio.',
        'articles' => [
            [
                'title' => 'Entrar al panel de control de tu sitio',
                'slug' => 'panel-de-control',
                'content' => <<<'MD'
El panel de control es donde administras los archivos de tu sitio, sus bases de datos, WordPress y otras opciones técnicas.

1. En el menú, entra a **Cuentas de alojamiento** y abre tu cuenta.
2. Pulsa **Panel de control**.

El panel se abre en una pestaña nueva, ya con tu sesión iniciada: no necesitas otra contraseña.

En la pestaña **Descripción general** de tu cuenta ves los **Visitantes**, las **Solicitudes** y el **Tráfico** de los últimos 30 días, y cuánto **Disco** usas.

Para subir archivos con un programa de FTP, necesitas la contraseña del panel/FTP. La cambias en **Servicios**, abriendo tu plan de alojamiento, en **Cambiar su contraseña del panel de control/FTP/SSH**.
MD,
            ],
            [
                'title' => 'Copias de seguridad: cómo restaurar tu sitio',
                'slug' => 'copias-de-seguridad',
                'content' => <<<'MD'
Hacemos copias de seguridad automáticas de tu sitio. Puedes ver y restaurar las que tengas disponibles tú mismo.

1. Entra a **Cuentas de alojamiento**, abre tu cuenta y ve a la pestaña **Copias de seguridad**.
2. Elige la copia de la fecha que necesitas y pulsa **Restaurar**.
3. Si también quieres recuperar los correos de esa fecha, marca **Restaurar también el correo**.
4. Marca **Lo entiendo, restaurar esta copia de seguridad** y pulsa **Restaurar copia de seguridad**.

**Importante:** los archivos y las bases de datos del sitio se reemplazan por los de la copia. Lo que hayas cambiado después de esa fecha se pierde. Si solo necesitas recuperar un archivo o una parte, abre un ticket antes de restaurar y te ayudamos.
MD,
            ],
        ],
    ],
    [
        'title' => 'Facturación y pagos',
        'slug' => 'facturacion-y-pagos',
        'description' => 'Pagar facturas, cambiar de plan y cancelar un servicio.',
        'articles' => [
            [
                'title' => 'Cómo pagar una factura',
                'slug' => 'pagar-una-factura',
                'content' => <<<'MD'
1. En el menú, entra a **Facturas**. Las pendientes aparecen como **No pagado** (o **Vencido**, si ya pasó la fecha).
2. Abre la factura.
3. En **¿Cómo desea pagar?**, elige el medio de pago y sigue los pasos. Si pagas en línea, te llevamos a la página de pago y luego vuelves al área de clientes; la factura se marca pagada apenas el pago se confirma.
4. Si pagas por transferencia, usa los datos que aparecen en la factura y, una vez hecha, pulsa **He pagado, subir mi justificante de transferencia** para enviarnos el comprobante.

Si tienes saldo a favor, puedes usarlo con **Aplicar crédito**.

Desde la misma factura puedes **Descargar PDF** o **Imprimir**.
MD,
            ],
            [
                'title' => 'Cambiar de plan o de ciclo de facturación',
                'slug' => 'cambiar-de-plan',
                'content' => <<<'MD'
1. En el menú, entra a **Servicios** y abre el servicio que quieres cambiar.
2. Pulsa **Cambiar de plan o de ciclo de facturación**.
3. Elige el plan o el ciclo nuevo. Antes de confirmar te mostramos el precio y cuánto se descuenta por los días que no usaste del periodo actual.
4. Confirma.

Si hay un monto a pagar, se genera una factura y el cambio se aplica apenas la pagas. Si el cambio te deja saldo a favor, queda como crédito en tu cuenta y se usa en tus próximas facturas.
MD,
            ],
            [
                'title' => 'Cancelar un servicio',
                'slug' => 'cancelar-un-servicio',
                'content' => <<<'MD'
1. En el menú, entra a **Servicios** y abre el servicio.
2. Pulsa **Solicitar cancelación**.
3. Elige cuándo:
   - **Fin del periodo de facturación**: el servicio sigue funcionando hasta el final del periodo que ya pagaste.
   - **Inmediata**: el servicio se cancela apenas procesamos la solicitud.
4. Si quieres, escribe la **Razón** y pulsa **Enviar solicitud de cancelación**.

Mientras no la procesemos, puedes arrepentirte con **Retirar solicitud**.

**Antes de cancelar un alojamiento**, descarga lo que necesites (archivos del sitio y correos): al cancelarse, el sitio, sus bases de datos y los buzones de correo se eliminan.
MD,
            ],
        ],
    ],
];
