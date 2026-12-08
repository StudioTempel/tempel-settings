# Rechtstreekse Dropbox-back-ups vanuit WordPress

De Hub beheert één Dropbox OAuth-koppeling, planning, bewaarbeleid en status. WordPress verstuurt het archief rechtstreeks naar Dropbox. Bewaar OAuth-tokens uitsluitend in de Hub. Gebruik voor alle onderstaande Hub-requests de bestaande HMAC-authenticatie en controleer per request of de opdracht aan de ondertekende site toebehoort.

## API onder `/api/tempel/v1/backups`

| Request | Contract |
|---|---|
| `POST /poll` | Bij `{"version":1,"transport":"dropbox-direct-v1"}` levert de Hub alleen compatibele opdrachten en zet hij `transport: "dropbox-direct-v1"` op de opdracht. Houd bestaande opdrachten vast aan hun oorspronkelijke transport. |
| `POST /{id}/upload` | Ontvangt `size`, `content_hash`, `transport: "dropbox-direct-v1"` en `part_bytes: 16777216`. Leg deze waarden vast. Geef bij herhaling dezelfde status en de eerstvolgende geverifieerde byte-offset terug als `offset` (integer, aanvankelijk 0). |
| `POST /{id}/parts/{offset}` | Ontvangt `size` en `content_hash` voor het deel. Accepteer alleen het verwachte offset, uitgelijnd op 16 MiB, en de verwachte lengte. Het laatste deel mag korter zijn. Controleer eerst Dropbox-metadata op het eigen vaste pad. Als dit deel al klopt, bevestig het en geef `{"offset": <volgende byte>}` terug. Anders geef een tijdelijke Dropbox-uploadlink terug als `{"upload_url":"https://content.dropboxapi.com/apitul/1/..."}`. |
| `POST /{id}/parts/{offset}/verify` | Ontvangt `{}`. Verifieer lengte en Dropbox `content_hash` onafhankelijk aan de hand van Dropbox-metadata. Leg de bevestiging vast en geef HTTP 200 met `{"offset": <volgende byte>}`. Geef bij ontbrekend of afwijkend deel een fout terug, zonder de offset te verhogen. Maak herhaling idempotent, ook na een verloren antwoord. |
| `POST /{id}/finish` | Ontvangt `{}`. Geef pas `status: "completed"` terug zodra alle delen geverifieerd zijn en een geordend herstelmanifest met offsets, lengtes, paden, deelhashes, totale lengte en archiefhash duurzaam is opgeslagen. Herhaling geeft dezelfde voltooiing terug. |
| `GET /{id}`, `POST /{id}/status` | Behoud de bestaande status- en foutafspraken. |

Gebruik `files/get_temporary_upload_link` voor het vaste pad per site, opdracht en deel. Kies een korte geldigheid, autorename uit en conflictmodus zonder overschrijven. Geef een bestaande afwijkende file als conflict terug. Laat de plugin een verlopen of verbruikte link herstellen via de metadata-check. Log geen tijdelijke links. De Hub ontvangt uitsluitend JSON en leest alleen Dropbox-metadata. De hash per deel en voor het hele archief volgt Dropbox SHA-256 over de aaneengeschakelde binaire SHA-256-hashes van blokken van 4 MiB.

## Herstel en uitrol

- Download alle delen rechtstreeks uit Dropbox, verifieer ieder deel en voeg de bytes in offsetvolgorde samen. Controleer vervolgens de volledige lengte en archiefhash voordat de originele ZIP in een geïsoleerde WordPress-testomgeving wordt geïmporteerd.
- Beheer bewaartermijnen per volledige set. Behoud bestaande back-ups inclusief de laatste herstelbare set. Ruim afgebroken sets pas na het verlopen van de opdracht op.
- Lever eerst Hub-ondersteuning. Laat lopende oude uploads afronden vóór de pluginupdate. Gebruik nooit het oude binaire endpoint voor een rechtstreekse opdracht. Test een archief groter dan één deel, een verlopen link, een verloren antwoord, onafhankelijke verificatie en daadwerkelijk herstel.

[Dropbox-documentatie over tijdelijke uploadlinks](https://docs.dropboxapi.com/dropbox-api/api-reference/user-endpoints/files/get-temporary-upload-link)
