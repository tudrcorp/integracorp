<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     * Clave usada en mapas de proveedores (Filament) y vistas públicas.
     * APIs requeridas en Google Cloud para la misma clave:
     * - Maps JavaScript API
     * - Places API
     * - Directions API (rutas y tiempos de recorrido)
     * Si la clave tiene "Restricciones de API", incluya las tres en la lista permitida.
     */
    'google_maps' => [
        'api_key' => env('GOOGLE_MAPS_API_KEY'),
        'default_lat' => (float) env('GOOGLE_MAPS_DEFAULT_LAT', 10.4806),
        'default_lng' => (float) env('GOOGLE_MAPS_DEFAULT_LNG', -66.9036),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI') ?: rtrim((string) env('APP_URL', ''), '/').'/app/entrar/google/callback',
    ],

    'chat_agent_registration' => [
        'portal_login_url' => env('CHAT_AGENT_PORTAL_URL', 'https://integracorp.tudrgroup.com/agents/login'),
        'business_whatsapp_phone' => env('CHAT_BUSINESS_WHATSAPP_PHONE', '584127018390'),
        'default_owner_code' => env('CHAT_AGENT_DEFAULT_OWNER_CODE', 'TDG-100'),
    ],

    'storefront' => [
        'whatsapp' => [
            'business' => env('STOREFRONT_WHATSAPP_BUSINESS', env('CHAT_BUSINESS_WHATSAPP_PHONE', '584127018390')),
            'quotes' => env('STOREFRONT_WHATSAPP_QUOTES', '584127018390'),
        ],
    ],

    'chat_agency_master_registration' => [
        'portal_login_url' => env('CHAT_AGENCY_MASTER_PORTAL_URL', env('APP_URL', 'https://integracorp.test').'/master/login'),
    ],

    'chat_agency_general_registration' => [
        'portal_login_url' => env('CHAT_AGENCY_GENERAL_PORTAL_URL', env('APP_URL', 'https://integracorp.test').'/general/login'),
    ],

    'chat_individual_quote' => [
        'default_owner_code' => env('CHAT_INDIVIDUAL_QUOTE_DEFAULT_OWNER_CODE', 'TDG-100'),
        'created_by_label' => env('CHAT_INDIVIDUAL_QUOTE_CREATED_BY', 'CHAT PUBLICO'),
        'placeholder_email' => env('CHAT_INDIVIDUAL_QUOTE_PLACEHOLDER_EMAIL', 'cotizacion-chat@integracorp.local'),
        'placeholder_phone' => env('CHAT_INDIVIDUAL_QUOTE_PLACEHOLDER_PHONE', '00000000000'),
    ],

    'company_associate_inclusion' => [
        'public_url' => env('COMPANY_ASSOCIATE_INCLUSION_PUBLIC_URL'),
        'production_pdf_url' => env(
            'COMPANY_ASSOCIATE_INCLUSION_PRODUCTION_PDF_URL',
            'https://integracorp.tudrgroup.com/storage/tarjeta-afiliacion/documentos/canales-de-comunicacion.pdf',
        ),
    ],

    'integracorp_api' => [
        'base_url' => env('INTEGRACORP_API_BASE_URL', 'http://127.0.0.1:4000'),
        'timeout' => (int) env('INTEGRACORP_API_TIMEOUT', 8),
        'api_key' => env('INTEGRACORP_API_KEY'),
    ],

    /*
     * Webhook de documentos hacia ViVEplus.
     * Token y secreto los provee ViVEplus por canal seguro; no se hardcodean.
     */
    'viveplus_documents' => [
        'webhook_url' => env('VIVEPLUS_DOCUMENTS_WEBHOOK_URL', 'https://vivepluss.com/api/documents/webhook'),
        'token' => env('VIVEPLUS_DOCUMENTS_WEBHOOK_TOKEN'),
        'signing_secret' => env('VIVEPLUS_DOCUMENTS_WEBHOOK_SECRET'),
        'timeout' => (int) env('VIVEPLUS_DOCUMENTS_WEBHOOK_TIMEOUT', 15),
        'max_file_bytes' => (int) env('VIVEPLUS_DOCUMENTS_WEBHOOK_MAX_FILE_BYTES', 10485760),
        'later_retry_delay_seconds' => (int) env('VIVEPLUS_DOCUMENTS_WEBHOOK_LATER_RETRY_DELAY', 120),
        'max_later_retries' => (int) env('VIVEPLUS_DOCUMENTS_WEBHOOK_MAX_LATER_RETRIES', 5),
    ],

    /*
     * Microservicio quote-pdf: calcula la Propuesta Económica de Tu Dr En Casa
     * y devuelve el PDF con el formato oficial. La clave la valida el servicio,
     * así que vive solo en el `.env` de ambos lados, nunca en el repositorio.
     * Con `enabled` en false el portal genera la propuesta como siempre.
     */
    'tudr_quote' => [
        'url' => env('TUDR_QUOTE_URL', 'https://cotizador.tudrgroup.com'),
        'key' => env('TUDR_QUOTE_KEY'),
        'timeout' => (int) env('TUDR_QUOTE_TIMEOUT', 10),
        'enabled' => (bool) env('TUDR_QUOTE_ENABLED', false),
    ],

    /*
     * Proveedores operados por ATENMEDI (CORPORACION VMC). Vacío = se reconocen
     * por el nombre del proveedor, que contiene «(ATENMEDI)». Para fijarlos:
     * ATENMEDI_SUPPLIER_IDS=15,428
     */
    'atenmedi' => [
        'supplier_ids' => array_values(array_filter(array_map(
            static fn (string $id): int => (int) trim($id),
            explode(',', (string) env('ATENMEDI_SUPPLIER_IDS', '')),
        ))),
    ],

    /*
     * Aliado IntegraCorp en Farmadoc. El token es el secreto fd_ del cliente API;
     * no se guarda en el repositorio. client_id es el cliente de Farmadoc al que
     * el endpoint de pedidos exige asociar la orden (el analista no lo ve).
     */
    'farmadoc' => [
        'base_url' => rtrim((string) env('FARMADOC_BASE_URL', 'https://farmasysdoc.test'), '/'),
        'token' => env('FARMADOC_TOKEN'),
        'partner_company' => env('FARMADOC_PARTNER_COMPANY', 'ALDO-2026-0021'),
        'client_id' => env('FARMADOC_CLIENT_ID'),
        'timeout' => (int) env('FARMADOC_TIMEOUT', 20),
        /*
         * Inventario de MENE GRANDE (solo existencias). Cliente API propio en Farmadoc, con el
         * permiso «inventario-mene-grande» y limitado a la IP de IntegraCorp.
         */
        'mene_grande_token' => env('FARMADOC_MENE_GRANDE_TOKEN'),
        /*
         * Cola de los envíos a Farmadoc (descuentos, fallas, refresco de inventario). «default» hasta
         * que exista un worker dedicado; con él: FARMADOC_QUEUE=farmadoc.
         */
        'queue' => env('FARMADOC_QUEUE', 'default'),
    ],

    /*
     * Webhook de UltraMsg (mensajes de WhatsApp recibidos). UltraMsg admite un solo
     * webhook por instancia y la instancia es la misma en desarrollo y producción:
     * se configura solo con la URL de producción. La clave va en la URL
     * (…/ultramsg/webhook/{secret}) porque UltraMsg no firma sus llamadas.
     * instance_id es opcional: si se indica, se rechaza lo que venga de otra instancia.
     */
    'ultramsg_webhook' => [
        'secret' => env('ULTRAMSG_WEBHOOK_SECRET'),
        'instance_id' => env('ULTRAMSG_INSTANCE_ID'),
    ],

    /*
     * WhatsApp al paciente cuando nace la orden de servicio de un servicio no cubierto
     * (medicamentos, laboratorios, imagenología y especialista), con pregunta SI/NO.
     * Se activa y se prueba en Operaciones → «WhatsApp al paciente» (apagado por defecto).
     * server_enabled es solo un freno de emergencia del servidor: en false no sale nada,
     * ni siquiera las pruebas, aunque la pantalla esté activada.
     */
    'service_order_patient_whatsapp' => [
        'server_enabled' => (bool) env('SERVICE_ORDER_PATIENT_WHATSAPP_ENABLED', true),
        'queue' => env('SERVICE_ORDER_PATIENT_WHATSAPP_QUEUE', 'default'),
    ],

];
