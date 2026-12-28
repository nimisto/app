# Translation Guidelines

The panel speaks nine languages: `en`, `ru`, `de`, `es`, `tr`, `cs`, `pl`, `fr` and `it`. English is written first, the others are
translated from it. An administrator chooses which of them an installation offers, so code must work with any subset.

## Files

| Domain | Files | Contents |
|--------|-------|----------|
| messages | `translations/messages.*.yaml` | The interface and notifications |
| emails | `translations/emails.*.yaml` | Mails |
| validators | `translations/validators.*.yaml` | Validation messages |

## Rules

1. **No text in code or templates.** Use a key: `|trans` in Twig, `$translator->trans()` in PHP. Scripts get their texts through
   `data-*` attributes.
2. **A key exists in every language**, at the same place in the file. The exception are `admin.*` and `notification.admin.*`:
   the administration area exists in English and Russian only. Pages for users must not use these keys.
3. **Every value is translated.** The same text as in English is right only for names, abbreviations, record types and examples
   such as `example.com`.
4. **Keys name the meaning:** `zone.created`, in English, `snake_case`, dots between the levels. No language and no colour or
   position in a key.
5. **When a rule changes, its message changes** in all languages.
6. **En dash (–), never the longer dash.**

The REST API and the ISPmanager channel always answer in English, whatever the language of the account. Do not add keys for them.

## Check

```bash
composer check:translations         # values that still equal the English text
composer check:translations:fresh   # English texts changed after they were translated
```

`translations/.translation-state.yaml` remembers which English text a translation was made from. After you have updated the
translations, record it:

```bash
composer translations:update-state -- --locale=de --domain=messages --keys=zone.created,zone.deleted
```

Corrections by native speakers are welcome, also of a single word.
