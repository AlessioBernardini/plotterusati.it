---
name: plotterusati-moderation
description: Modera gli annunci in stato "Da pubblicare" su www.plotterusati.it valutando sia testo che immagini (pubblica i validi, marca Spam gli spam, elimina i pertinenti senza foto dopo 7 giorni, segnala i dubbi).
---

# Moderazione Annunci — www.plotterusati.it

Usa questa skill quando l'utente chiede di moderare/vagliare gli annunci di `www.plotterusati.it` oppure durante l'esecuzione dell'automazione schedulata.

## Procedura Operativa

1. **Scarica la coda "Da pubblicare" e le immagini**:
   Esegui lo script helper locale:
   ```powershell
   powershell -NoProfile -ExecutionPolicy Bypass -File "$env:USERPROFILE\.gemini\config\scripts\plotterusati-moderation.ps1" -Action fetch
   ```
   Se `count=0`, rispondi brevemente che non ci sono annunci in attesa di moderazione e termina.

2. **Ispeziona testo e immagini di ogni annuncio**:
   - Leggi `%TEMP%\plotterusati-moderation\pending.json` con `read_file`.
   - Per **ogni** annuncio che ha file in `local_images`, apri almeno la prima immagine con `read_file` per verificare visivamente che l'immagine sia pertinente, non sia spam/fuori tema e **controllane l'orientamento** (se è ruotata di 90°, 180° o 270° rispetto al verso corretto).

3. **Classifica ogni annuncio secondo le regole concordate**:
   - **PUBBLICA (`publish`)**: annuncio **in italiano** chiaramente pertinente al mondo **plotter / stampa grande formato / DTF / DTG / UV / sublimazione / calandre / laminatrici / taglierine / inchiostri / consumabili / supporti / ricambi** **CON almeno 1 immagine pertinente**.
     - Sono **validi** anche: locandine promozionali o foto catalogo di plotter/attrezzature pertinenti, e prezzi simbolici o assenti (es. `€0`, `€1`, `€1.000` per macchine nuove/trattativa riservata).
   - **SPAM (`spam`)**: annuncio palesemente spam (prodotti o servizi estranei come abbigliamento, coupon, cosmetici, elettronica consumer, sensori ambientali generici, link/pubblicità off-topic, testi in lingue straniere non pertinenti al settore).
   - **ELIMINA (`delete`)**: annuncio pertinente **senza immagini** (`has_images == 0` e `images_count == 0`) con età **`age_days >= 7`**. Non marca spam né banna l'utente.
   - **ATTESA FOTO** *(non inviare nell'apply)*: annuncio pertinente **senza immagini** con **`age_days < 7`**. Resta in `Da pubblicare` per dare 7 giorni all'inserzionista; segnalalo nel report con i giorni rimanenti.
   - **DUBBIO** *(non inviare nell'apply)*: casi ambigui (es. annuncio pertinente ma in lingua straniera, annunci "Cerco / Compro", immagine illeggibile o di dubbia pertinenza). Resta in `Da pubblicare`; segnalalo nel report per revisione manuale.

   - **ROTAZIONE IMMAGINI (`rotate_images`)**: per qualsiasi annuncio destinato a `publish` che abbia una o più foto ruotate (es. foto storte di lato o capovolte), calcola i gradi di rotazione **oraria** necessari per raddrizzarla (`90`, `180` o `270`, dove `90` ruota in senso orario di un quarto di giro e `270` in senso antiorario) e aggiungi l'elemento in `rotate_images` con `id_ad`, `index` (indice 1-based dell'immagine come riportato in `images[].index`) e `degrees`. L'endpoint ruota prima le immagini sul server (originale + miniatura) e poi pubblica l'annuncio.

4. **Applica le decisioni**:
   Scrivi il file JSON `%TEMP%\plotterusati-moderation\decision.json`:
   ```json
   {
     "dry_run": false,
     "rotate_images": [
       { "id_ad": 10108, "index": 1, "degrees": 90 }
     ],
     "publish": [10101, 10102, 10108],
     "spam": [10103, 10105, 10106],
     "delete": [10090]
   }
   ```
   *(Se stai eseguendo un test o l'automazione è in modalità Dry-Run, passa `-DryRun` oppure imposta `"dry_run": true`.)*
   Poi esegui:
   ```powershell
   powershell -NoProfile -ExecutionPolicy Bypass -File "$env:USERPROFILE\.gemini\config\scripts\plotterusati-moderation.ps1" -Action apply -PayloadPath "$env:TEMP\plotterusati-moderation\decision.json"
   ```

5. **Report finale sintetico in italiano**:
   Riporta una tabella riepilogativa con:
   - Annunci **Pubblicati** (ID, titolo)
   - Annunci **Marcati Spam** (ID, titolo, motivo)
   - Annunci **Eliminati** (senza foto ≥ 7 giorni: ID, titolo, età)
   - Annunci **In attesa foto (< 7 giorni)** (ID, titolo, giorni trascorsi)
   - Annunci **Dubbi** lasciati in coda (ID, titolo, motivo)
