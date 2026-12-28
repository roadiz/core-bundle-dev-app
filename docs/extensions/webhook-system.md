# Custom-form webhook system

This document describes the webhook system for CustomForms, which allows automatic dispatch of form submission data to external CRM systems.

## Overview

When a CustomForm is submitted, the webhook system can automatically send the form data to external services like Brevo, Mailchimp, HubSpot, Zoho CRM, or any custom HTTP endpoint.

## Features

- **Multiple Providers**: Built-in support for popular CRM systems.
- **Field Mapping**: Map CustomForm fields to provider-specific fields.
- **Async Processing**: Webhooks are dispatched asynchronously via Symfony Messenger, on the `async` transport: a worker (`bin/console messenger:consume async`) must be running.
- **Idempotency**: Each webhook dispatch uses the CustomFormAnswer ID to ensure idempotent processing.
- **Retry Logic**: Failed webhooks are automatically retried via Symfony Messenger's retry mechanism.
- **Extensible**: Easy to add custom webhook providers at project level.

## Supported providers

### Built-in providers

1. **Brevo (Sendinblue)** - `brevo`
2. **Mailchimp** - `mailchimp`
3. **HubSpot** - `hubspot`
4. **Zoho CRM** - `zoho_crm`
5. **Generic HTTP** - `generic_http`

We recommend using the Generic HTTP provider for testing purposes only, as it allows sending webhooks to any HTTP endpoint and will store authorization data in the database.
Implement your own provider for production use cases.

## Configuration

### 1. Environment variables

Configure provider credentials in your `.env` file:

```bash
# Brevo (Sendinblue)
APP_BREVO_WEBHOOK_KEY=your-api-key-here

# Mailchimp (format: key-server, e.g., abc123-us1)
APP_MAILCHIMP_WEBHOOK_KEY=your-api-key-here

# HubSpot
APP_HUBSPOT_WEBHOOK_KEY=your-api-key-here

# Zoho CRM
# See https://accounts.zoho.com/oauth/serverinfo
APP_ZOHO_CRM_WEBHOOK_ACCOUNT_URL='https://accounts.zoho.eu'
APP_ZOHO_CRM_WEBHOOK_SO_ID=
APP_ZOHO_CRM_WEBHOOK_CLIENT_ID=
APP_ZOHO_CRM_WEBHOOK_CLIENT_SECRET=
```

### 2. Custom-form configuration

In the Roadiz admin panel:

1. Navigate to **Custom Forms**
2. Edit the desired custom form
3. Go to **Webhook** tab
4. Enable webhook and configure:
   - **Enable Webhook**: Check to activate
   - **Webhook Provider**: Select from dropdown (e.g., `Brevo`)
   - **Field Mapping**: Map form fields to provider fields
   - **Extra Configuration**: Provider-specific settings

#### Field mapping example

Map your CustomForm field names to provider field names:

```json
{
  "email": "email",
  "first_name": "FIRSTNAME",
  "last_name": "LASTNAME",
  "company": "COMPANY"
}
```

#### Extra configuration examples

**Brevo:**
```json
{
  "list_id": "123"
}
```

**Mailchimp:**
```json
{
  "audience_id": "abc123xyz",
  "status": "subscribed"
}
```

**Generic HTTP:**
```json
{
  "url": "https://your-webhook-endpoint.com/api/webhook",
  "method": "POST",
  "auth_header": "Bearer your-token-here"
}
```

## How it works

1. User submits a CustomForm
2. The answer is flushed, then `CustomFormAnswerSubmittedEvent` is dispatched
3. `CustomFormWebhookSubscriber` checks if webhooks are enabled
4. If enabled, a `CustomFormWebhookMessage` is dispatched to Symfony Messenger once the transaction is committed. It
   only holds the answer identifier: the webhook configuration, which may hold credentials, is never stored in the
   transport nor in failed messages
5. `CustomFormWebhookMessageHandler` processes the message asynchronously:
   - Loads the CustomFormAnswer, and skips it when the answer was deleted or the webhook disabled since
   - Reads the webhook provider, field mapping and configuration from the custom form, as they are when handled
   - Maps form fields to provider fields
   - Sends the webhook to the external system
6. If the webhook fails, Symfony Messenger will retry based on the retry policy

`mapAnswerData()` adds metadata keys to the mapped fields: `_submitted_at`, `_ip` and `_custom_form_answer_id`, plus
`_locale`, the language the answer was submitted in, once the custom form is translated. Built-in CRM providers drop
keys starting with `_`; the generic HTTP provider sends them.

## Creating custom webhook providers

To add a custom webhook provider in your project:

### 1. Create Provider class

```php
<?php

declare(strict_types=1);

namespace App\CustomForm\Webhook\Provider;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\AbstractCustomFormWebhookProvider;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class MyCustomProvider extends AbstractCustomFormWebhookProvider
{
    public function __construct(
        HttpClientInterface $httpClient,
        LoggerInterface $logger,
        #[\SensitiveParameter]
        private ?string $apiKey = null,
    ) {
        parent::__construct($httpClient, $logger);
    }

    public function getName(): string
    {
        return 'my_custom';
    }

    public function getDisplayName(): string
    {
        return 'My Custom CRM';
    }

    public function isConfigured(): bool
    {
        // Check if required configuration is present
        return !empty($this->apiKey);
    }

    public function getConfigSchema(): array
    {
        return [
            'project_id' => [
                'type' => 'text',
                'label' => 'Project ID',
                'required' => true,
                'help' => 'Your project identifier',
            ],
        ];
    }

    public function sendWebhook(
        CustomFormAnswer $answer,
        array $fieldMapping = [],
        array $extraConfig = []
    ): bool {
        $mappedData = $this->mapAnswerData($answer, $fieldMapping);
        
        // Implement your webhook logic here
        try {
            $response = $this->httpClient->request('POST', 'https://api.example.com/webhook', [
                ...self::REQUEST_LIMITS, // timeout and max_duration
                'json' => $mappedData,
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'X-Project-ID' => $extraConfig['project_id'] ?? throw new \InvalidArgumentException('Project ID is required in extraConfig'),
                ],
            ]);

            $statusCode = $response->getStatusCode();
            if ($statusCode >= 200 && $statusCode < 300) {
                $this->logSuccess($answer, 'Webhook sent successfully');
                return true;
            }

            $this->logError($answer, sprintf('API returned status code: %d', $statusCode));
            return false;
        } catch (\Throwable $e) {
            // Never log the message of the exception: it holds the URL of the request.
            $this->logError($answer, 'Failed to send webhook', $e);
            throw $e;
        }
    }
}
```

### 2. Register as service

Any webhook provider can be autowired using `roadiz_core.custom_form_webhook_provider` tag.

Add to your `config/services.yaml`:

```yaml
services:
    App\CustomForm\Webhook\Provider\MyCustomProvider:
        arguments:
            $apiKey: '%env(APP_CUSTOM_API_KEY)%'
        tags: ['roadiz_core.custom_form_webhook_provider']
```

### 3. Add Environment Variable

Declare the variable with an empty value in the committed `.env`, and set the real value outside the repository
(see [Passing secrets to a provider](#passing-secrets-to-a-provider)):

```bash
# .env (committed)
APP_CUSTOM_API_KEY=
```

## Security

- **Access Control**: Webhook configuration requires `ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS` role
- **Credentials of the configuration**: a `getConfigSchema()` field with `'secret' => true`, as the `auth_header` of the
  generic HTTP provider, is never displayed (an empty field keeps the stored value). It is forgotten when the provider
  changes, or when a field of `url` type changes, unless it is given again
- **Logs**: failures are logged, and kept by the failure transport, with the host, the status code and the class of the
  exception. Only the message of an `\InvalidArgumentException` thrown by a provider is kept: never put a credential in
  it. Exclude the `http_client` channel from your production Monolog handlers: Symfony logs full URLs there

### Passing secrets to a provider

The field mapping and the **Extra Configuration** are stored in clear in the database (`webhookExtraConfig` column of
the custom form): except for `secret` fields, they are readable by every user granted
`ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS`, and they are present in every database dump. Never put an API key, a token or an `auth_header` there: keep the extra
configuration for non-secret settings such as a list or audience ID.

To send a secret, develop your own provider (see [Creating custom webhook providers](#creating-custom-webhook-providers))
and inject the secret as a constructor argument from an environment variable:

```yaml
# config/services.yaml
services:
    App\CustomForm\Webhook\Provider\MyCustomProvider:
        arguments:
            $apiKey: '%env(APP_CUSTOM_API_KEY)%'
        tags: ['roadiz_core.custom_form_webhook_provider']
```

Symfony resolves `%env(APP_CUSTOM_API_KEY)%` at runtime from, in order: real environment variables (set by your
container orchestrator or hosting), the [secrets vault](https://symfony.com/doc/current/configuration/secrets.html)
(`bin/console secrets:set APP_CUSTOM_API_KEY`), then the dotenv files. With dotenv, set the value in the non-committed
`.env.local` (or `.env.prod.local`) and keep an empty default in `.env`. Mark the constructor argument
`#[\SensitiveParameter]` so it never appears in stack traces, and make `isConfigured()` return `false` when it is empty:
the provider then refuses to send instead of calling the CRM without credentials.

Built-in providers follow the same pattern: their keys come from the `APP_*_WEBHOOK_*` variables above, never from the
extra configuration. The Generic HTTP provider is the exception, its `auth_header` lives in the extra configuration:
use it for testing only.

## Troubleshooting

### Webhook not being sent

1. Check that webhooks are enabled for the CustomForm
2. Verify the provider is configured (check environment variables)
3. Check Symfony Messenger logs for errors
4. Verify the provider is registered in the service container

### Provider configuration not working

1. Check environment variable names match exactly
2. Restart PHP-FPM/web server after changing environment variables
3. Check provider's `isConfigured()` method returns true

### Field mapping issues

1. Ensure JSON is valid (use a JSON validator)
2. Check field names match exactly (case-sensitive)
3. Verify provider accepts the field names you're mapping to

## Testing

To test webhook providers without actually sending data:

1. Use the `GenericHttpWebhookProvider` with a test endpoint like [webhook.site](https://webhook.site)
2. Configure your CustomForm with the test URL
3. Submit the form and check the webhook.site dashboard

Example configuration:
```json
{
  "url": "https://webhook.site/your-unique-id",
  "method": "POST"
}
```
