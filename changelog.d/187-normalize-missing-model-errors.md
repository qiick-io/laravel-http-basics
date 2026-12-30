### Security

- With debug disabled, API 404 responses use `Not Found` in fleet JSON and Problem Details for Laravel's default missing-model and missing-enum-case messages, keeping model names, IDs and enum class names out of the public response (#187).
