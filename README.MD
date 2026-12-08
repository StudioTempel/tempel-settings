## Tempel

AI, beheer en gereedschap voor websites van Studio Tempel.

### Tempel AI en bedrijfs-DNA

Tempel bevat een optionele redactiebalk voor Gutenberg, de klassieke editor en
ACF-velden. Het centrale bedrijfs-DNA wordt automatisch als context gebruikt.
De OpenAI-sleutel kan versleuteld via **Tempel → AI & DNA** worden opgeslagen.
Voor geautomatiseerde uitrol kan de
sleutel veiliger buiten WordPress worden ingesteld via de constante of
server-omgevingsvariabele `TEMPEL_AI_OPENAI_API_KEY`; deze heeft voorrang op de
opgeslagen waarde.

De assistent staat na installatie uit. Activeer hem pas nadat rollen, lokale
dag- en maandlimieten en een harde bestedingslimiet in het OpenAI-platform zijn
ingesteld. Tekstinhoud en antwoorden worden niet in het lokale logboek bewaard.

### CSP-rapportage naar Tempel Hub

Op gekoppelde sites die CSP-rapportage ondersteunen, verzamelt Tempel meldingen
van openbare bezoekerspagina’s. Een lege rapportage betekent dat Tempel geen
meldingen ontving. Dit is bezoekersrapportage en geen actieve websitescan.

Tempel voegt voor geschikte CSP-headers uit WordPress een `report-uri` toe als
er nog geen bestemming is. Beheer je CSP bij hosting of CDN, dan kun je daar
het lokale endpoint uit **Tempel Hub** als rapportagebestemming configureren.
Voor URLs met standaard permalinks is dat
`https://jouwsite.nl/wp-json/tempel/v1/csp-violations`. Laat de bestaande
policy en eventuele bestaande rapportagebestemmingen intact. Zonder native
rapportage kan CSP de luisteraar zelf blokkeren.

Gebruik op elke site een servercron die vervallen WordPress-taken uitvoert,
bijvoorbeeld elke vijf minuten via WP-CLI:

```cron
*/5 * * * * /pad/naar/wp --path=/pad/naar/wordpress cron event run --due-now
```

De plugin registreert de dagelijkse taak `tempel_csp_send_daily` en plant
eventuele retries apart. Gebruik bij multisite de juiste site via `--url`.
