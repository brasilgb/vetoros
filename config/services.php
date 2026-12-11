<?php

return [
    'monitor' => [
        'token' => env('A1_MONITOR_API_TOKEN'),
    ],
    'vetorchat' => [
        'widget_key' => env('VETORCHAT_WIDGET_KEY'),
        'script_url' => env('VETORCHAT_SCRIPT_URL', 'https://vetorleads.com.br/widget.js'),
    ],

    'web_chat' => [
        'url' => env('VETORLEADS_WEB_CHAT_URL'),
        'token' => env('VETORLEADS_WEB_CHAT_TOKEN'),
    ],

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
    'crm_abrasil' => [
        'registration_check_token' => env('CRM_REGISTRATION_CHECK_TOKEN'),
    ],

    'waha' => [
        'base_url' => env('WAHA_BASE_URL'),
        'api_key' => env('WAHA_API_KEY'),
        'webhook_url' => env('WAHA_WEBHOOK_URL'),
        'webhook_secret' => env('WAHA_WEBHOOK_SECRET'),
    ],

    // Emissão fiscal nativa. A conta Spedy é da plataforma: a chave da empresa
    // titular cadastra cada tenant como empresa emissora e nunca é exibida a ele.
    // Links assinados de PDF/XML de NFS-e enviados ao cliente final (VETOR-FISCAL-05.3).
    'fiscal_links' => [
        'days' => (int) env('FISCAL_SHARED_LINK_DAYS', 30),
    ],

    // Fatura do contrato SaaS personalizado: texto opcional com o meio de pagamento combinado.
    'saas_billing' => [
        'payment_instructions' => env('SAAS_BILLING_PAYMENT_INSTRUCTIONS'),
    ],

    'spedy' => [
        'environment' => env('SPEDY_ENVIRONMENT', 'sandbox'),
        'base_urls' => [
            'sandbox' => 'https://sandbox-api.spedy.com.br/v1',
            'production' => 'https://api.spedy.com.br/v1',
        ],
        'owner_api_key' => env('SPEDY_OWNER_API_KEY'),
        'webhook_secret' => env('SPEDY_WEBHOOK_SECRET'),
        'timeout' => (int) env('SPEDY_TIMEOUT', 30),
        'technical_responsible' => [
            'federal_tax_number' => env('SPEDY_TECH_RESPONSIBLE_CNPJ'),
            'contact_name' => env('SPEDY_TECH_RESPONSIBLE_NAME'),
            'email' => env('SPEDY_TECH_RESPONSIBLE_EMAIL'),
            'phone' => env('SPEDY_TECH_RESPONSIBLE_PHONE'),
        ],
    ],

    // VETORML-13: sincronização do manual com a base de conhecimento do VetorML (outbox + fila). Credencial própria
    // (knowledge:manage + knowledge:write + knowledge:read) em arquivo. Desligado por padrão.
    'vetorml_knowledge' => [
        'enabled' => (bool) env('VETORML_KNOWLEDGE_SYNC_ENABLED', false),
        'application' => env('VETORML_KNOWLEDGE_APPLICATION', 'vetoros'),
        'document' => env('VETORML_KNOWLEDGE_DOCUMENT', 'vetoros-manual'),
        'url' => env('VETORML_KNOWLEDGE_URL'),
        'token_file' => env('VETORML_KNOWLEDGE_TOKEN_FILE'),
        'token' => env('VETORML_KNOWLEDGE_TOKEN'),
        'tenant' => env('VETORML_KNOWLEDGE_TENANT', 'platform'),
        'base_id' => env('VETORML_KNOWLEDGE_BASE_ID'),
        'language' => env('VETORML_KNOWLEDGE_LANGUAGE', 'pt-BR'),
        'timeout' => (int) env('VETORML_KNOWLEDGE_TIMEOUT', 10),
        'max_attempts' => (int) env('VETORML_KNOWLEDGE_MAX_ATTEMPTS', 12),
        'retention_days' => (int) env('VETORML_KNOWLEDGE_RETENTION_DAYS', 30),
    ],

    // VETORML-13: assistente do manual. Credencial própria só de leitura (knowledge:search). Desligado por padrão;
    // VETORML_ASSISTANT_TENANTS (ids separados por vírgula) limita a liberação gradual, vazio = todos.
    'vetorml_assistant' => [
        'enabled' => (bool) env('VETORML_ASSISTANT_ENABLED', false),
        'url' => env('VETORML_ASSISTANT_URL', env('VETORML_KNOWLEDGE_URL')),
        'token_file' => env('VETORML_ASSISTANT_TOKEN_FILE'),
        'token' => env('VETORML_ASSISTANT_TOKEN'),
        'tenant' => env('VETORML_ASSISTANT_TENANT', 'platform'),
        'base_id' => env('VETORML_ASSISTANT_BASE_ID', env('VETORML_KNOWLEDGE_BASE_ID')),
        'tenants' => env('VETORML_ASSISTANT_TENANTS', ''),
        'timeout' => (int) env('VETORML_ASSISTANT_TIMEOUT', 4),
        'cache_seconds' => (int) env('VETORML_ASSISTANT_CACHE_SECONDS', 600),
    ],
];
