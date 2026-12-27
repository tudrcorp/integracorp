<?php

declare(strict_types=1);

/**
 * Puerta de entrada del CRM de atención por WhatsApp.
 *
 * n8n entrega el handoff aquí. La petición solo verifica la firma y encola
 * en Redis: no abre sesión, no usa la cola `database` y no consulta afiliados.
 */
return [

    'secret' => env('CRM_HANDOFF_SECRET', ''),

    /** Segundos de margen del reloj entre n8n e IntegraCorp. */
    'tolerance' => (int) env('CRM_HANDOFF_TOLERANCE', 300),

    /**
     * Producción: `redis`. En local, sin Redis, `sync` guarda el sobre en la
     * misma petición. `database` se ignora para no usar la tabla `jobs`.
     */
    'queue_connection' => env('CRM_HANDOFF_QUEUE_CONNECTION', 'redis'),

    /**
     * Dónde se recuerda un handoff ya recibido. Producción: `crm-inbox` (Redis).
     * Local sin Redis: `file`.
     */
    'cache_store' => env('CRM_HANDOFF_CACHE_STORE', 'crm-inbox'),

    'queue' => env('CRM_HANDOFF_QUEUE', 'inbox'),

    /** Tope por IP y por minuto. n8n sale de una sola IP. */
    'rate_per_minute' => (int) env('CRM_HANDOFF_RATE_PER_MINUTE', 600),

    'max_bytes' => 65536,

    'idempotency_ttl_days' => 7,

    /** POST /webhook/handoff/takeover de n8n. Vacío: Tomar no silencia al bot. */
    'takeover_url' => env('CRM_N8N_TAKEOVER_URL', ''),

    /**
     * POST /webhook/handoff/reply de n8n. Vacío: se arma con la URL de Tomar,
     * cambiando takeover por reply.
     */
    'reply_url' => env('CRM_N8N_REPLY_URL', ''),

    /**
     * POST /webhook/handoff/document de n8n. Vacío: se arma con la URL de Tomar,
     * cambiando takeover por document.
     */
    'document_url' => env('CRM_N8N_DOCUMENT_URL', ''),

    /**
     * POST /webhook/handoff/release de n8n. Vacío: se arma con la URL de Tomar,
     * cambiando takeover por release.
     */
    'release_url' => env('CRM_N8N_RELEASE_URL', ''),

    /**
     * Finalizar conversación: el bot vuelve a responder y el próximo mensaje del cliente abre una
     * conversación nueva. Vacío: usa la URL de Tomar cambiando takeover por finish.
     */
    'finish_url' => env('CRM_N8N_FINISH_URL', ''),

    'takeover_key' => env('CRM_N8N_HANDOFF_KEY', ''),

    /**
     * Supervisión WhatsApp: métricas del bot (webhook de solo lectura en n8n). Vacío: usa la URL de
     * Tomar cambiando takeover por metrics.
     */
    'metrics_url' => env('CRM_N8N_METRICS_URL', ''),

    /** Salud de n8n. Vacío: /healthz en el mismo host y puerto de la URL de Tomar. */
    'n8n_health_url' => env('CRM_N8N_HEALTH_URL', ''),

    /**
     * Evolution API (número de WhatsApp del bot), en el mismo servidor. Solo se consulta el estado
     * de la conexión; la clave nunca sale de este servidor. Clave vacía: la salud de WhatsApp se
     * muestra como «sin configurar».
     */
    'evolution' => [
        'url' => env('CRM_EVOLUTION_URL', 'http://127.0.0.1:8081'),
        'key' => env('CRM_EVOLUTION_API_KEY', ''),
        'instance' => env('CRM_EVOLUTION_INSTANCE', 'sol'),

        /**
         * Líneas que el bot Sol atiende (deben coincidir con EVOLUTION_INSTANCES del bot). La primera
         * es la principal; la de medicamentos coincide con EVOLUTION_INSTANCE_MEDICAMENTOS del bot.
         */
        'instances' => env('CRM_EVOLUTION_INSTANCES', 'sol,sol2'),
        /**
         * Líneas de Coordinación de Medicamentos, separadas por coma (p. ej. «sol2,sol3»): varios números
         * con el mismo guion. Debe coincidir con EVOLUTION_INSTANCE_MEDICAMENTOS del bot; se atienden
         * aunque no estén en «instances».
         */
        'medicamentos_instance' => env('CRM_EVOLUTION_INSTANCE_MEDICAMENTOS', 'sol2'),

        /**
         * Secreto que Evolution manda al bot en el encabezado X-Webhook-Secret (EVOLUTION_WEBHOOK_SECRET
         * del bot). Sin él no se configura el webhook de una línea: el bot rechazaría sus mensajes.
         */
        'webhook_secret' => env('CRM_EVOLUTION_WEBHOOK_SECRET', ''),

        /**
         * «Números WhatsApp» solo ve y toca instancias que empiezan con este prefijo y no están
         * protegidas: el mismo Evolution atiende otros sistemas (p. ej. «farmadoc», MariamIA).
         */
        'manageable_prefix' => env('CRM_EVOLUTION_MANAGEABLE_PREFIX', 'sol'),
        'protected_instances' => env('CRM_EVOLUTION_PROTECTED_INSTANCES', 'farmadoc'),

        /** A dónde manda Evolution los mensajes de las líneas de Sol (n8n, dentro de la red de Docker). */
        'bot_webhook_url' => env('CRM_EVOLUTION_BOT_WEBHOOK_URL', 'http://n8n:5678/webhook/whatsapp'),
        'bot_webhook_events' => ['MESSAGES_UPSERT', 'MESSAGES_UPDATE'],

        /** Carpeta del bot en el servidor (solo para mostrar los comandos de una línea nueva). */
        'bot_deploy_path' => env('CRM_BOT_DEPLOY_PATH', '/home/whatsapp-sales-agent/deploy'),
    ],

    /**
     * «Derivar a Farmadoc»: el analista pasa el caso a la Bandeja WhatsApp de Farmadoc (farmasysdoc) por la misma
     * API que usa el bot con la opción 2 (POST /api/external/whatsapp-handoffs). La clave es un cliente API de
     * farmasysdoc con el permiso «derivaciones-sol2», limitado a la IP de este servidor. Sin URL o clave, la acción
     * no aparece.
     */
    'farmadoc' => [
        'handoff_url' => env('CRM_FARMADOC_HANDOFF_URL', ''),
        'token' => env('CRM_FARMADOC_HANDOFF_TOKEN', ''),
        'whatsapp_number' => env('CRM_FARMADOC_WHATSAPP_NUMBER', ''),
        'timeout' => (int) env('CRM_FARMADOC_TIMEOUT', 12),
        /** Archivos del cliente que viajan al expediente de Farmadoc: tope por archivo (Farmadoc acepta hasta 10 MB). */
        'max_file_mb' => (int) env('CRM_FARMADOC_MAX_FILE_MB', 10),
    ],

    /**
     * «Chatear» desde la ficha del paciente (Operaciones): el analista abre la conversación por WhatsApp.
     * `line` es la instancia de Evolution por la que siempre se le escribe al paciente y a la que él responde
     * (sol2). Si está desconectada no se abre el chat: no se le escribe desde otro número.
     */
    'patient_chat' => [
        'line' => env('CRM_PATIENT_CHAT_LINE', 'sol2'),
    ],

    /**
     * Archivos que el analista adjunta desde su computadora y le envía al cliente (PDF, imagen, Word, Excel).
     * Se guardan en el disco privado de los adjuntos y se borran a los mismos días de resguardo (media.retention_days).
     * El bot los recibe en base64: 10 MB de archivo son ~14 MB de petición (revisar client_max_body_size en nginx).
     */
    'outgoing_files' => [
        'max_mb' => (int) env('CRM_OUTGOING_FILE_MAX_MB', 10),
        'directory' => 'crm/sent',
    ],

    /**
     * Archivos que el cliente envía por WhatsApp (POST /api/crm/handoff/media). n8n los descarga de
     * Evolution y los manda en base64, firmados como el resto. Se guardan en el disco privado y, al
     * cerrar la conversación, el analista los agrega al caso de telemedicina del paciente.
     * Videos: no se reciben (el bot avisa al cliente que no los procesa).
     */
    'media' => [
        'max_mb' => (int) env('CRM_MEDIA_MAX_MB', 16),

        /** Días que se guarda el archivo en el disco del CRM desde que llegó. La copia agregada al caso de telemedicina no se borra. */
        'retention_days' => (int) env('CRM_MEDIA_RETENTION_DAYS', 180),

        'disk' => env('CRM_MEDIA_DISK', 'local'),

        'directory' => 'crm/attachments',

        /** Minutos que vale el enlace firmado de descarga que ve el analista. */
        'link_minutes' => 30,

        /** Tipo real del archivo (leído del contenido) => [tipo para la pantalla, extensión]. */
        'allowed' => [
            'application/pdf' => ['document', 'pdf'],
            'image/jpeg' => ['image', 'jpg'],
            'image/png' => ['image', 'png'],
            'image/webp' => ['image', 'webp'],
            'image/heic' => ['image', 'heic'],
            'image/heif' => ['image', 'heif'],
            'audio/ogg' => ['audio', 'ogg'],
            'audio/mpeg' => ['audio', 'mp3'],
            'audio/mp4' => ['audio', 'm4a'],
            'audio/aac' => ['audio', 'aac'],
            'audio/amr' => ['audio', 'amr'],
            'application/msword' => ['document', 'doc'],
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['document', 'docx'],
            'application/vnd.ms-excel' => ['document', 'xls'],
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['document', 'xlsx'],
        ],
    ],

    /** Minutos seguidos caído antes de avisar a los SUPERADMIN por la campanita y por correo. */
    'health_alert_minutes' => (int) env('CRM_HEALTH_ALERT_MINUTES', 2),

    /** Clave pública para que el navegador acepte avisos. Vacía: el botón no se ofrece. */
    'push_public_key' => env('CRM_PUSH_VAPID_PUBLIC_KEY', ''),

    /** Clave privada. La usa el aviso al caer un caso. No sale al navegador. */
    'push_private_key' => env('CRM_PUSH_VAPID_PRIVATE_KEY', ''),

    'push_subject' => env('CRM_PUSH_VAPID_SUBJECT', 'mailto:crm@tudrencasa.com'),

    /** Minutos de espera en que la bandeja pasa a ámbar y a rojo. */
    'sla' => [
        'warn_minutes' => (int) env('CRM_INBOX_SLA_WARN_MINUTES', 5),
        'late_minutes' => (int) env('CRM_INBOX_SLA_LATE_MINUTES', 15),
        /** Minutos sin respuesta del analista que lo atiende: se avisa al supervisor y cuenta como abandono en las estadísticas. */
        'abandon_minutes' => (int) env('CRM_INBOX_SLA_ABANDON_MINUTES', 30),
        /**
         * Minutos que un cliente puede esperar sin respuesta de nuestro equipo: pasado esto sale la modal
         * roja a todo el área y cualquier compañero puede atender el caso (tomarlo o relevar a quien lo tiene).
         */
        'relay_minutes' => (int) env('CRM_INBOX_SLA_RELAY_MINUTES', 5),
    ],

    /** Casos en atención que un analista puede llevar a la vez. 0 lo desactiva. */
    'max_active_per_analyst' => (int) env('CRM_INBOX_MAX_ACTIVE', 8),

    /**
     * Reintento automático de lo que no salió por WhatsApp. Solo mensajes recientes: un texto
     * que llega una hora tarde confunde más que ayuda; ese lo reintenta el analista a mano.
     */
    'retry' => [
        'window_minutes' => (int) env('CRM_INBOX_RETRY_WINDOW_MINUTES', 15),
        'max_attempts' => (int) env('CRM_INBOX_RETRY_MAX_ATTEMPTS', 3),
        'batch' => (int) env('CRM_INBOX_RETRY_BATCH', 20),
    ],

    /** Minutos sin señal de la bandeja tras los que un analista cuenta como desconectado. */
    'presence_offline_minutes' => (int) env('CRM_INBOX_PRESENCE_OFFLINE_MINUTES', 5),

    /** Horas que se guarda una propuesta calculada y nunca enviada antes de borrar el PDF. */
    'draft_ttl_hours' => (int) env('CRM_INBOX_DRAFT_TTL_HOURS', 24),

    /** Moneda en que SolIA cotiza. Se antepone al monto de la propuesta. */
    'quote_currency' => env('CRM_INBOX_QUOTE_CURRENCY', 'USD'),

    /**
     * Respuestas de respaldo: solo se usan mientras el supervisor no haya cargado ninguna
     * en la Biblioteca de atención. No se envían solas.
     * {cliente} es el primer nombre del cliente; {propuesta}, el número y monto de la cotización.
     * Un texto con {propuesta} solo se ofrece si el caso trae cotización.
     */
    'quick_replies' => [
        ['label' => 'Pedir cédula', 'text' => '{cliente}, ¿me confirmas la cédula del titular para revisar tu ficha?'],
        ['label' => 'Revisar propuesta', 'text' => 'Tengo aquí tu propuesta {propuesta}. ¿La revisamos juntos?'],
        ['label' => 'Un momento', 'text' => 'Dame un momento, {cliente}. Ya estoy revisando tu caso.'],
    ],

];
