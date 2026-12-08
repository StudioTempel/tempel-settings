# Templeton operation-codes

De plugin stuurt onderstaande vaste `operation`-waarden naar `POST /api/tempel/v1/responses`. Een centrale regel met `operation: "*"` geldt voor iedere waarde; andere regels moeten exact matchen.

## Strategie en controle

- `dna` — bedrijfs-DNA genereren of gericht bijwerken.
- `optimization` — een bestaande pagina analyseren en een verbeterplan voorstellen.

## Editoracties

- `editor_generate` — nieuwe tekst schrijven.
- `editor_generate_section` — een websiteonderdeel schrijven.
- `editor_generate_repeater_rows` — nieuwe rijen voorstellen voor een ACF-repeater.
- `editor_rewrite` — bestaande tekst herschrijven.
- `editor_improve` — spelling en leesbaarheid verbeteren.
- `editor_shorten` — tekst verkorten.
- `editor_expand` — tekst uitbreiden.
- `editor_translate_en` — tekst naar Engels vertalen.
- `editor_translate_nl` — tekst naar Nederlands vertalen.

Nieuwe codes worden alleen toegevoegd via een expliciete pluginwijziging, zodat regels in Tempel CRM voorspelbaar blijven.
