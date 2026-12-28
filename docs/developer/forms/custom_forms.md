---
title: Building custom forms
---

# Building custom forms

Building a custom form looks like building a node, but it is a lot simpler! Let's have a look at structure image.

![image](./img/custom-form.svg){.align-center}

After creating a custom form, you add some question. The questions are the CustomFormField type.

The answer is saved in two entities:
- in CustomFormAnswer
- in CustomFormFieldAttribute

The CustomFormAnswer will store the IP and the submitted time.
While question answer will be in CustomFormFieldAttribute with the CustomFormAnswer id and the CustomFormField id.

To change custom forms, their fields and answers from your own code, use the
[custom form and attribute services](./application-services.md).

## Translating a custom form

A custom form and its fields hold the **default translation** values. Other translations are optional: a custom form
is translated as soon as it has at least one translated value. Every translated value falls back, one by one, to the
default translation value when it is empty: an untranslated custom form is rendered exactly as before.

Translatable values are the display name, description, notification emails, success message, confirmation email
subject and group labels of the custom form, and
the label, description, placeholder and choice labels of each field. The field names, the group names used as
`data-group` keys, and the **choice values** do not change with the translation: a choice is always submitted and stored
as its default translation text, so answers in every translation can be compared and exported together.

Custom forms are rendered in the request translation (`_locale` attribute or query parameter, resolved like any
Roadiz request). In a headless context, pass it to both endpoints:

```http
GET {{baseUrl}}/api/custom_forms/:id/definition?_locale=en
POST {{baseUrl}}/api/custom_forms/:id/post?_locale=en
```

The definition `enum` keeps the default translation choices, while `enum_titles` holds the translated labels. Without
`_locale`, the default translation is used. Every new answer records the locale it was submitted in
(`CustomFormAnswer::getLocale()`), which a project can use to send a confirmation email in the right language.

Once a custom form is translated, notification emails go to the recipients of the answer language (falling back to
the custom form ones), and the answer language appears in the notification email, as the last `locale` column of the
CSV export, and as the `_locale` webhook metadata. Untranslated custom forms keep their outputs unchanged.

In your own code, read translated values with the `…For()` accessors, for example
`CustomForm::getDisplayNameFor($translation)` or `CustomFormField::getChoicesFor($translation)`, and build the public
form with the `translation` option of `CustomFormsType`.

### Success message and confirmation email subject

A custom form can define a **success message**, shown to the respondent once an answer is submitted, and a
**confirmation email subject**. Both are optional and translatable; when neither the translation nor the custom form
defines one, the accessors return `null` and the generic texts are used. The success message (Markdown) is shown on the
`customFormSentAction` page and normalized as `successMessage` with the custom form, in the request or node-source
translation, so a headless front-end can display it after a successful `POST`.

Roadiz does not send confirmation emails itself: a project sending one on `CustomFormAnswerSubmittedEvent` can read the
subject in the answer language:

```php
$answer = $event->getCustomFormAnswer();
$translation = null !== $answer->getLocale()
    ? $translationRepository->findOneByLocaleAndAvailable($answer->getLocale())
    : null;
$subject = $answer->getCustomForm()->getConfirmationEmailSubjectFor($translation)
    ?? $translator->trans('my.confirmation.subject', locale: $answer->getLocale());
```

## Overriding allowed file mime types

*Documents* fields accept a default mime type list:
`application/pdf`, `application/x-pdf`, `image/avif`, `image/heif`, `image/heic`, `image/webp`,
`image/jpeg`, `image/png`, `image/gif`.

To override it, fill the field **Default values** (in *Manage custom forms* / your field) with a
comma-separated list of mime types. It replaces the default list entirely:

```
image/svg+xml, application/pdf
```

Max upload size is not part of that list: it comes from the `fileUploadMaxSize` form option
(`10m` by default) when building `CustomFormsType`.

## Exposing a custom form in your API

Custom-form can be filled in a headless context, using \_definition and \_post endpoints:

```http
GET {{baseUrl}}/api/custom_forms/:id/definition
```

Custom form definition is a **JSON form schema** meant to give your frontend application a recipe to build a HTML form:

```json
{
    "title": "",
    "type": "object",
    "properties": {
        "subject": {
            "type": "string",
            "title": "Subject",
            "attr": {
                "data-group": null,
                "placeholder": null
            },
            "description": "Est aut quas eum error architecto.",
            "propertyOrder": 1
        },
        "email": {
            "type": "string",
            "title": "Email",
            "attr": {
                "data-group": null,
                "placeholder": null
            },
            "description": "Email address",
            "widget": "email",
            "propertyOrder": 2
        },
        "test": {
            "title": "TEST",
            "type": "object",
            "properties": {
                "message": {
                    "type": "string",
                    "title": "Message",
                    "attr": {
                        "data-group": "TEST",
                        "placeholder": null
                    },
                    "widget": "textarea",
                    "propertyOrder": 1
                },
                "fichier": {
                    "type": "string",
                    "title": "File",
                    "attr": {
                        "data-group": "TEST",
                        "placeholder": null
                    },
                    "widget": "file",
                    "propertyOrder": 2
                }
            },
            "required": [
                "fichier"
            ],
            "attr": {
                "data-group-wrapper": "test"
            },
            "propertyOrder": 3
        }
    },
    "required": [
        "subject",
        "email",
        "test"
    ]
}
```

Then you can send your data to the **post** endpoint using *FormData* and respecting field hierarchy:

![image](./img/custom_form_post.webp){.align-center}

```http
POST {{baseUrl}}/api/custom_forms/:id/post
```

If there are any error, a *JSON* response will give you details fields-by-fields.

If post is successful, API will respond an empty `202 Accepted` response

![image](./img/custom_form_post_response.webp){.align-center}

Then you will be able to see all your form submissions in the Roadiz back office:

![image](./img/custom_form_entry.webp){.align-left}

In Manage custom forms section / Answers

![image](./img/custom_form_answers.webp){.align-center}

::: tip
Any file attached to your custom-form answers will be uploaded as private documents.
:::

![image](./img/custom_form_response.webp){.align-center}
