# Changelog

## [6.6.0] - 2026-12-15

### Added
- **PNG als verlustfreies WebP** (Einstellungen → *PNG-Dateien*): Neben „wie Fotos umwandeln“ und „PNG“ gibt es jetzt „WebP verlustfrei“. Jedes Pixel bleibt erhalten, Schrift und Linien in Grafiken bleiben scharf, die Dateien sind aber meist ein gutes Drittel kleiner als PNG. Gemessen an drei PNG-Bildern mit 400 px Breite: 107–142 KB als PNG, 72–86 KB als verlustfreies WebP. Clients ohne WebP bekommen weiterhin PNG.
  - Umgesetzt für alle drei Konverter: vips (`lossless`), Imagick (`webp:lossless`) und GD (`IMG_WEBP_LOSSLESS`, PHP ab 8.1 mit libgd ab 2.2.5).
  - Der Cache-Pfad bekommt den Zusatz `-png2`. „wie Fotos umwandeln“ und „PNG“ (`-png1`) behalten ihre Cache-Pfade, bestehende Cache-Dateien bleiben gültig.
  - Die bisherige Einstellung bleibt erhalten: „PNG-Grafiken verlustfrei ausliefern: ja“ ist jetzt „PNG“.
  - `Helper::pngMode()` mit den Konstanten `PNG_CONVERT`, `PNG_KEEP`, `PNG_WEBP_LOSSLESS`; `Helper::pngLossless()` bleibt (nur `PNG_KEEP`).

## [6.5.0] - 2026-11-18

### Added
- **PNG-Grafiken verlustfrei ausliefern** (neue Option unter *Einstellungen*, Standard: aus): PNG-Dateien werden dann nicht in AVIF/WebP umgewandelt, sondern als PNG ausgeliefert – verkleinert, aber verlustfrei. AVIF (Qualität 60) und WebP machen kleine Schrift und feine Linien in Schaubildern sichtbar unscharf, bei Fotos fällt das nicht auf. Fotos (JPEG) werden weiterhin umgewandelt. Die PNG-Dateien sind größer als AVIF.
  - Ist die Option aus, ändert sich nichts – auch nicht der Cache-Pfad, bestehende Cache-Dateien bleiben gültig. Eingeschaltet bekommt der Cache-Pfad den Zusatz `-png1`.

## [6.4.0] - 2026-11-12

### Added
- **Bild-Cache vorwärmen – nach den Seiten der Website** (neue Unterseite *Media Manager → Media Negotiator → Bild-Cache vorwärmen*): liest die Sitemaps (je YRewrite-Domain), ruft alle Seiten ab und sammelt genau die Bildadressen, die dort vorkommen – inklusive aller `srcset`-Breiten von media_srcset, `data-src`/`data-srcset`, `poster` und `og:image`. Jede wird einmal je Format angefragt, das der Negotiator auf diesem Server tatsächlich ausliefert (ist AVIF abgeschaltet oder WebP bevorzugt, entfällt AVIF). Läuft in Häppchen mit Fortschrittsbalken, lässt sich anhalten und fortsetzen; mehrere Bilder gleichzeitig (einstellbar, über curl_multi). Nach einem Go-live oder Cache-Leeren wartet so kein Besucher mehr auf die Umwandlung – bei AVIF sonst mehrere Sekunden je Bild.
- Konsole: `php redaxo/bin/console media:negotiator:warmup --pages [--concurrency=4] [--sitemap=URL]` – dasselbe für Cronjobs; `--sitemap` für Server, die die eigene Domain nicht erreichen, oder Staging. Ohne `--pages` bleibt der bisherige Modus (jedes Bild in jedem Negotiator-Typ).
- Ist keine einzige Seite erreichbar (z. B. weil der Server seine eigene Domain nicht aufrufen kann), meldet das Vorwärmen das deutlich, statt „Fertig“ anzuzeigen.

### Fixed
- **`media:negotiator:warmup` war nie aufrufbar:** In `package.yml` stand der Befehl unter `console: commands:` – REDAXO 5 erwartet `console_commands:`. Außerdem erbt der Befehl jetzt von `rex_console_command` (sonst bricht die Konsole mit „Call to undefined method …::setPackage()“ ab).

## [6.3.2] - 2026-11-11

### Fixed
- **Hängende Apache-Prozesse mit Imagick:** ImageMagick mit OpenMP startet für jede Umwandlung einen Thread-Pool. Unter mod_php (Apache prefork) ist das nicht fork-sicher, Worker konnten nach einer Umwandlung dauerhaft hängen bleiben. `max_execution_time` greift dabei nicht. Imagick läuft jetzt standardmäßig mit 1 Thread (`Imagick::setResourceLimit()`), einstellbar unter *Einstellungen → Imagick: maximale Threads*; 0 = Vorgabe von ImageMagick. Zusätzlich gelten Speichergrenzen, standardmäßig 256 MB Arbeitsspeicher und 512 MB Memory-Map, einstellbar unter *Imagick: Arbeitsspeicher* und *Imagick: Memory-Map*. Darüber lagert ImageMagick auf die Festplatte aus, ein großes Bild belegt also nicht mehr hunderte MB je Apache-Prozess. Auf dem Server gesetzte Werte (`MAGICK_THREAD_LIMIT`, `MAGICK_MEMORY_LIMIT`, `MAGICK_MAP_LIMIT`) haben Vorrang. Erkennbar war das Problem an leeren AVIF-Ordnern im Media-Manager-Cache: Ein hängender Prozess schreibt das umgewandelte Bild nie in den Cache, deshalb startet jeder neue Aufruf die Umwandlung wieder. Alle Imagick-Aufrufe (Umwandlung, sRGB-Vorverarbeitung, Demo) laufen über `Helper::newImagick()`.
- **Kein Imagick mehr bei Bildern aus dem Cache:** Für AVIF-Clients gehört der verwendete Konverter zum Cache-Pfad. Um ihn zu bestimmen, wurde bei jedem Bildaufruf ein Imagick-Objekt erzeugt und die Formatliste abgefragt, auch wenn das Bild längst im Cache lag. Die Liste wird jetzt im Addon-Cache gespeichert, mit den Versionen von Imagick und ImageMagick als Schlüssel. Ein Update einer der beiden baut sie neu auf.

- **Update leert den Media-Manager-Cache nicht mehr jedes Mal:** `update.php` leerte seit 6.3.0 bei jedem Update den kompletten Media-Manager-Cache. Danach musste jedes Bild beim nächsten Aufruf neu umgewandelt werden, und der Server stand unter Volllast. Das geschieht jetzt nur noch beim Update von einer Version vor 6.3.0, für die es gedacht war. Liegengebliebene `blob_*`-Dateien werden weiterhin entfernt.

Der Cache-Pfad und die erzeugten Bilder bleiben unverändert. Beim Update auf 6.3.2 bleibt der Media-Manager-Cache erhalten.

## [6.3.1] - 2026-10-03

### Fixed
- **PHP 8.5:** `imagedestroy()` durch `unset()` ersetzt. Die Funktion ist seit PHP 8.0 wirkungslos und erzeugt ab PHP 8.5 bei jedem konvertierten Bild eine Deprecation-Meldung im Systemlog. (#40)

## [6.3.0] - 2026-10-02

> **Hinweis zum Update:** Beim Update wird der Media-Manager-Cache automatisch geleert. Alle Derivate werden beim nächsten Abruf neu erzeugt, in besserer Qualität.

### Fixed
- **AVIF-Qualität wird von allen Konvertern respektiert**
  - Imagick: Der AVIF-Coder von ImageMagick liest die Qualität aus `setCompressionQuality()`, `imagickConvert()` setzte nur `setImageCompressionQuality()`. Jedes AVIF entstand deshalb mit der Coder-Vorgabe 50. Jetzt werden beide gesetzt. (#39, @alexwenz; Auslöser war #36, @danspringer)
  - libvips: `vipsConvert()` übergab `.avif` als Buffer-Format, das libvips nicht kennt. AVIF über vips schlug daher immer fehl, und GD/Imagick sprangen still ein, obwohl Setup-Seite und Cache-Key „libvips“ meldeten. Jetzt wird HEIF mit `compression=av1` geschrieben.
- **Keine zweite verlustbehaftete Kodierung mehr**: Das Ergebnis der Effektkette ging seit 6.2.2 als JPEG (mit der `jpg_quality` des Media Managers) an den Konverter und wurde dort ein zweites Mal komprimiert. Es wird jetzt verlustfrei als PNG übergeben – gemessen rund 1,8 dB PSNR besser bei gleicher Dateigröße. (#39, @alexwenz)
- **srcset-Breiten bekommen ein eigenes Cache-Verzeichnis je Format**: Typen der Form `<typ>__<breite>` (media_srcset) wurden nicht als Negotiator-Typ erkannt. Wer eine Breite zuerst abrief, bestimmte das ausgelieferte Format für alle Browser. (#39, @alexwenz)
- **Original-Medienpfad bleibt nach der Konvertierung erhalten**: Die konvertierte Temp-Datei wird nur noch als Quelle gesetzt (`setSourcePath()` statt `setMediaPath()`). Bisher landete der Temp-Pfad als `media_path` im Header-Cache; Addons, die daraus URLs bauen (z. B. `media_manager_responsive`), lieferten nicht existierende `blob_….avif`-URLs aus. (#38, @alexwenz)
- **Content-Disposition mit Originalnamen**: Ausgehandelte Bilder heißen beim Speichern `bildname.avif` bzw. `bildname.webp` statt `blob_<uniqid>.avif`. (#38, @alexwenz)
- **Temp-Dateien werden aufgeräumt**: Die `blob_*`-Dateien unter `cache/addons/media_negotiator/` werden am Ende des Requests gelöscht. (#38, @alexwenz)
- **„Imagick erzwingen“ wirkt wieder**: Seit 6.2.1 wurde die Einstellung ignoriert. Imagick steht damit wieder vorne – bei WebP immer, bei AVIF, solange die AVIF-Pipeline auf „Automatisch“ steht.
- Hinweistexte zur WebP-/AVIF-Qualität korrigiert: Die Werte gelten für alle Konverter, nicht nur für Imagick.

### Added
- **Konfigurierbare AVIF-Pipeline**: Neue Einstellung `avif_converter_preference` (`auto`, `vips`, `gd`, `imagick`). In `auto` gilt libvips > GD > Imagick. (#37)
- `Helper::gdConvert()` als dritter Konverter neben vips und Imagick. Server, auf denen nur GD verfügbar ist, können damit wieder AVIF/WebP erzeugen. (#36, @danspringer)
- `update.php` leert den Media-Manager-Cache und alte `blob_*`-Dateien, damit keine Header-Datei mehr auf eine nicht existierende Temp-Datei zeigt.
- Hilfe-Seite (README) im Backend; README mit Installationshinweisen für Linux/Plesk und einem Text, den man an den Hoster schicken kann. (#37)

### Changed
- Setup-Seite und Demo-Cache zeigen den tatsächlich verwendeten Konverter je Format. (#37)
- Einstellungsseite: Bei deaktiviertem AVIF werden die AVIF-Felder gesperrt und erklärt; das Inline-Script nutzt die CSP-Nonce von REDAXO. (#37)

### Danke
An @alexwenz für die gründliche Analyse und die Fixes in #38 und #39 und an @danspringer für #36, der das AVIF-Qualitätsproblem ins Rollen gebracht hat.

## [6.2.2] - 2026-06-29

### Fixed
- **Focus-Point-Crop bleibt bei WebP/AVIF erhalten**: `rex_effect_negotiator` verwendet in `convertWithFallback()` jetzt die aktuell prozessierte Quelle aus der Effektkette (`$this->media->getSource()`) statt den Original-Dateipfad (`getMediaPath()`).
- Damit gehen Crops aus vorgeschalteten Effekten (z. B. Focus-Point-Fit) bei ausgehandelten Formaten nicht mehr verloren.

- **Converter-Kette vereinfacht**: vips und Imagick geben nun direkt den konvertierten Bild-Blob zurück (statt `GdImage`), womit der GD-Fallback entfällt. Fallback bei fehlschlagenden Konvertern ist jetzt das Original-Format (JPEG/PNG).
- `Helper::vipsConvert()` und `Helper::imagickConvert()` liefern `string|false` statt `GdImage|false` – GD wird nicht mehr zum Dekodieren der Converter-Ausgabe verwendet.
- `rex_effect_negotiator` nutzt eine `convertWithFallback()`-Methode mit `try/catch(\Throwable)`, um Converter-Fehler abzufangen ohne den Media-Request zu blockieren.
- Konvertierter Blob wird über `setSourceFromBlob()` als Temp-Datei mit korrekter Format-Extension (`.webp`, `.avif`) gespeichert, was korrekte Content-Type- und Content-Disposition-Header sicherstellt.
- Gesamte `execute()`-Logik in einen `try/catch(\Throwable)`-Block gewrappt, damit Negotiator-Fehler niemals einen Media-Manager-Request abbrechen.

## [6.2.0] - 2026-05-06

### Added
- **Bild-Request-Probe**: Die Setup-Seite lädt jetzt ein echtes 1×1-Pixel-Bild gegen das Backend und liest dabei den vom Browser tatsächlich bei Bild-Requests gesendeten Accept-Header aus. Damit wird korrekt angezeigt, ob der Browser `image/avif` und `image/webp` unterstützt – unabhängig vom Accept-Header des HTML-Seiten-Requests.
- Neuer Backend-API-Endpunkt `rex_api_media_negotiator_probe` (Backend-only, CSRF-frei für die Probe) speichert das Probe-Ergebnis in der Session und liefert es per JSON.
- „Media Negotiator würde liefern"-Badge aktualisiert sich nach der Probe automatisch per JS auf den tatsächlichen Wert (AVIF/WebP/Original), inklusive Thumbs-up-Icon bei echtem Upgrade.
- Accept-Header wird nun getrennt angezeigt: Seiten-Request vs. Bild-Request.
- `Helper::avifDisabled()` von `private` auf `public` hochgestuft.

### Fixed
- Alle per JS oder `data-*`-Attribut verwendeten URLs werden jetzt mit `rex_url::backendController([...], false)` gebaut (kein `&amp;` in Fetch-/`img.src`-Kontexten).
- Langer Accept-Header und User-Agent-String brechen nun korrekt um (`overflow-wrap`, `white-space: pre-wrap`).
- Warning-Zustand in `$statusRow` und `renderProbeState()` verwendet keine eigenen Textfarb-Klassen mehr – Bootstrap `list-group-item-warning` regelt Farben vollständig.
- Veraltete Kommentare in `Helper.php` zur Safari-Accept-Header-Problematik aktualisiert (gefixt in Safari 16.4: „Fixed the accept header to correctly indicate AVIF support").

## [6.1.4] - 2026-05-04

### Changed
- Die Architektur ist jetzt bewusst getrennt: Der Negotiator verwendet fuer AVIF/WebP automatisch **libvips > Imagick > GD**, waehrend der Effekt `srgb_preprocess` fuer ICC-zu-sRGB-Konvertierungen wieder ausschliesslich auf **Imagick** setzt.
- README auf den tatsaechlichen Stand gebracht: libvips wird nur fuer den Negotiator beschrieben, nicht mehr fuer den ICC-Fix.

### Fixed
- Dokumentation und Changelog korrigiert: Der vorherige Eintrag zu `6.1.3` suggerierte faelschlich einen aktiven vips-basierten ICC-Fix-Pfad. Tatsaechlich bleibt der farbkritische ICC-Workflow wieder auf dem bewaehrten Imagick-Pfad.

## [6.1.3] - 2026-05-04

### Added
- **libvips-Support**: Wenn die PHP-Extension `vips` installiert ist, wird sie automatisch bevorzugt eingesetzt (Priorität: vips › imagick › GD). libvips ist 3–8× schneller als Imagick und benötigt rund 10× weniger Arbeitsspeicher, da es im Streaming-Verfahren arbeitet statt das gesamte Bild in den RAM zu laden.
- `Helper::vipsPossible()`: Erkennt ob die vips-Extension verfügbar ist.
- `Helper::vipsConvert()`: Konvertiert einen Image-Blob via libvips zu WebP oder AVIF.
- `Helper::getForceImagick()`: Extrahiert die `force_imagick`-Config in eine eigene Methode.
- Setup-Seite zeigt libvips-Status und -Version an.
- Hinweis in der Setup-Übersicht wenn libvips aktiv ist.

## [6.1.2] - 2026-05-04

### Performance
- Konfigurationswerte (`webp_quality`, `avif_quality`, `preferred_format`, `ua_fallback`, `disable_avif`) werden jetzt per Request in statischen Eigenschaften gecacht – `rex_config::get()` wird nicht mehr bei jedem Effekt-Aufruf wiederholt aufgerufen.
- `gd_info()` wird nur noch einmal pro Request ausgeführt (gecacht in `$gdInfoCache`).
- `webpPossible()` und `avifPossible()` werden pro Request gecacht.
- Format-Auflösung (Accept-Header + UA-Parsing) findet jetzt nur noch einmal statt: `boot.php` und `rex_effect_negotiator` teilen sich das Ergebnis via `Helper::getRequestOutputFormat()`.

## [6.1.1] - 2026-05-04

### Fixed
- Imagick-Speicherleck behoben: `Imagick::destroy()` wird nun nach jeder Konvertierung in `imagickConvert()` und im `srgb_preprocess`-Effekt explizit aufgerufen, da Imagick nativen C-Heap-Speicher hält, den der PHP-Garbage-Collector nicht automatisch freigibt.
- `getImagickFormats()` cacht das Ergebnis jetzt prozessweit in `$imagickFormatsCache`, sodass pro Request nur noch eine einzige `Imagick`-Instanz erzeugt wird (statt einer pro `webpPossible()`/`avifPossible()`-Aufruf).

## [6.1.0] - 2026-05-02

### Added
- Neuer Effekt `srgb_preprocess` zum farbverwalteten Konvertieren von Uploads mit ICC-Profilen nach sRGB vor der weiteren Media-Manager-Verarbeitung.
- Mitgeliefertes Zielprofil `data/icc/sRGB Profile.icc` für echte ICC-zu-sRGB-Transformation im Effekt.
- Neue Backend-Seite `ICC Fix` zur Mehrfach-Zuweisung und Entfernung des sRGB/ICC-Fix-Effekts auf mehreren Media-Manager-Typen.

### Changed
- `srgb_preprocess` verwendet jetzt eine echte ICC-Profiltransformation mit anschließend erneut eingebettetem sRGB-Profil statt eines einfachen Colorspace-Switches.
- Typen-Zuweisung in `MediaTypeManager` verallgemeinert, sodass sowohl der Negotiator-Effekt als auch der neue ICC-Fix-Effekt über denselben Verwaltungsweg bulk-zugewiesen werden können.
- Setup-Seite auf lazy geladene Demo-Bilder umgestellt (kein base64-Embedding und keine Inline-Konvertierung mehr beim Seitenaufruf).
- Entfernte experimentelle AJAX-Seite zur massenhaften Vorab-Erzeugung von Derivaten.
- README auf den aktuellen Stand gebracht.

## [6.0.2] - 2026-04-28

- MIME-Header korrigiert: `Content-Type` wird bei AVIF/WebP nun als `image/avif` bzw. `image/webp` gesetzt.
- Config-Seite erweitert: `preferred_format` ist jetzt als UI-Feld verfügbar (Konsistenz zu `default_config`).
- Setup-Seite bereinigt: JS-Einbindung entfernt, `setup_compare.js` wird nur noch zentral über `boot.php` geladen.

## [6.0.1] - 2026-04-28

- imagedestroy auf setupseite entfernt 

## [6.0.0] - 2026-04-28

### Breaking Changes
- Namespace auf `FriendsOfRedaxo\MediaNegotiator` umgestellt.
- Cache-Key-Strategie für Negotiator-Derivate geändert (Format + Quality + relevante Config), bestehende Derivate werden damit neu aufgebaut.

### Added
- Vollständige i18n für Deutsch/Englisch (`lang/de_de.lang`, `lang/en_gb.lang`).
- Neue Konfigurationsoptionen:
  - `webp_quality` (0–100, Standard 80)
  - `avif_quality` (0–100, Standard 60)
  - `ua_fallback` (User-Agent-Fallback bei fehlenden expliziten Accept-Formaten)
  - `preferred_format` (`avif` oder `webp`)
- Neue Backend-Seite zur Mehrfach-Zuweisung des Negotiator-Effekts auf Media-Manager-Typen (Bulk Add/Remove, Append/Prepend).
- Setup-Seite als 3-Panel-Ansicht überarbeitet (Server, Browser, Demo).
- Demo-Vergleich mit Side-by-Side-Slider und Format-Auswahl ergänzt.

### Changed
- Formatentscheidung berücksichtigt `preferred_format` in Accept- und UA-Fallback-Pfaden.
- Browser-Fähigkeitserkennung in `getBrowserFormatSupport()` von serverseitiger Codec-Verfügbarkeit entkoppelt.
- Demo-Bilder auf der Setup-Seite verwenden die aktiven Addon-Einstellungen (Engine/Codec-Entscheidung, Quality, AVIF-Disable, Preferred-Format).
- JS-Initialisierung für Setup-Vergleich auf REDAXO-Backend-Navigation (`rex:ready`) und robuste Event-Delegation ausgelegt.

### Fixed
- #8: Wildcards (`*/*`, `image/*`) werden nicht mehr als AVIF/WebP-Support gewertet.
- Safari/UA-Erkennung korrigiert (Browser-Support-Anzeige vs. tatsächliche Server-Auslieferung getrennt).
- `webpPossible()`/`avifPossible()` korrigiert (OR-Logik statt fehlerhafter UND-Verknüpfung).
- SVG/GIF/ICO werden im Effekt korrekt übersprungen (#28).
- Imagick-Konvertierung gegen Laufzeitfehler abgesichert (Fallback auf Original statt 500, #31).
- Typisierung und Rückgabewerte in Helper/Effekt-Klassen nachgezogen (`GdImage|false`-Checks etc.).
- Konfigurations-Radios auf stabile 1/0-Werte umgestellt.

## [5.0.3] - 22.01.2025
- #29 / fix error messages
- Check if PHP and GD is compiled with avif support

## [5.0.2] - 24.10.2024
- #23 / fix error on addon page when Imagick is not available 

## [5.0.1] - 23.10.2024
- fix addon page

## [5.0.0] - 23.10.2024
- use new extensionpoint MEDIA_MANAGER_INIT in Redaxo >= 5.18 instead of patching media_manager.php / #18
- new addon page for settings

## [4.1.0] - 19.10.2024
- move addon backend page into the media manager addon as a subpage / #22 

## [4.0.4] - 23.10.2023
- add hint if method is already changed for setup
- ui improvements on config page


## [4.0.3] - 19.10.2023
- fix version in package.yml


## [4.0.2] - 18.10.2023
- fix version in package.yml


## [4.0.1] - 17.10.2023
- add error handling for imagick demo image generation in addon settings / #16 
- add imagick version in addon settings


## [4.0.0] - 14.10.2023

- add option to disable avif generation (some servers d not have avif codecs installed) / #15


## [4.0.0alpha1] - 05.08.2023

-  remove params
- now for working correctly the media_manager.php file must be changed which shloud ensure correct function of the caching mechanism
- MIGRATION: 
  Die Datei media_manager.php des media manager Addons muss angepasst werden. 
  Die Anleitung dazu findet sich auf der Setup Seite des Addons.
  Dies ist notwendig um die Cache-Funktionalität korrekt zu gewährleisten. 




## [3.0.0] - 01.08.2023

- Added check to confirm whether file is already cached or not
- MIGRATION: alle Media-Manager Effekte die den Negotiator nutzen müssen einmal bearbeitet werden. 
  Dabei muss das neue Parameterfeld "Name dieses Effekts" auf den Namen des Effekts gesetzt werden, welcher den Negotiator nutzt.
  Das Feld sollte den korrekten Wert bereits als default tragen.



## [2.2.2] - 31.07.2023

- check added if Imagick supports webp or avif as output formats



## [2.2.1] - 28.07.2023

- Settings page shows which functions are available and which output formats are possible



## [2.2.0] - 28.07.2023

- Added setting to force usage of Imagick. F.e. when GD is not supporting avif as expected.



## [2.1.0] - 27.07.2023

- Imagick is now used as fallback when the PHP version is compiled without webp or avif support
- fix issues for setting the cache path correctly



## [2.0.0] - 02.03.2023

- deliver original file when image can not be converted to avif or webp [#1](https://github.com/AndiLeni/media_negotiator/issues/1)



## [1.1.1] - 22.02.2023

- fix issue with php 8.1 where gd is not compiled with avif support / [#3](https://github.com/AndiLeni/media_negotiator/issues/3)



## [1.1.0] - 06.02.2023

- the effect could not be applied to any profile because it was set to a fixed name



## [1.0.0] - 05.02.2023

- initial release
