# Consent Mode v2 Lite

Plugin WordPress leggero per **Google Consent Mode v2** e il consenso ai cookie secondo il GDPR: un solo file, nessuna dipendenza, nessun servizio esterno a pagamento.

*English summary below.*

## Cosa fa

- **Consent Mode v2:** tutto negato di default (`ad_storage`, `ad_user_data`, `ad_personalization`, `analytics_storage`) finché il visitatore non sceglie.
- **Banner cookie integrato:** pulsanti "Accetta" e "Rifiuta" con lo stesso peso visivo, come chiedono le linee guida del Garante Privacy. Il visitatore non viene ricontattato per 180 giorni (configurabile). Lo shortcode `[cm2_preferences]` riapre il banner.
- **Tag:** Google Tag Manager, GA4, Google Ads e Meta Pixel. Il Meta Pixel si carica **solo dopo il consenso**.
- **Attribuzione delle campagne:** `gclid`, `wbraid`, `gbraid`, `fbclid` e UTM, salvati per 30 giorni **solo se il visitatore ha accettato**.
- **Conversioni automatiche:** clic su link `tel:`, clic su WhatsApp (`wa.me`, `api.whatsapp.com`) e invii di Contact Form 7. Gli eventi arrivano nel `dataLayer`, in GA4, come conversioni Google Ads (con etichetta) e come eventi Meta (`Lead`, `Contact`).

## Installazione

1. Copia `consent-mode-v2-lite.php` in `wp-content/plugins/consent-mode-v2-lite/`.
2. Attiva il plugin da **Plugin**.
3. Vai in **Impostazioni → Consent Mode v2** e inserisci solo gli ID che usi.

## API JavaScript

```js
window.cm2.setConsent('granted'); // oppure 'denied', se usi un tuo banner
window.cm2.getConsent();          // 'granted' | 'denied' | null
window.cm2.getAttribution();      // { gclid, fbclid, utm, channel, landing } | null
window.cm2.track('form', { ref: 'ordine-1234' }); // conversione personalizzata
```

Eventi inviati al `dataLayer`: `cm2_consent_update`, `generate_lead`, `contact_whatsapp`, `contact_phone`.

## Note

- Il plugin aiuta a rispettare il GDPR ma non sostituisce una consulenza legale: la cookie policy e la scelta dei tag restano responsabilità del titolare del sito.
- Se usi già un banner (Iubenda, Complianz, ecc.), disattiva quello integrato e chiama `window.cm2.setConsent()` dal tuo.

---

## English summary

Lightweight, single-file WordPress plugin for **Google Consent Mode v2**: default-denied consent, a built-in GDPR cookie banner with equal-weight Accept/Reject buttons, GTM / GA4 / Google Ads / Meta Pixel (Meta loaded only after consent), 30-day ad-click attribution stored only with consent, and automatic conversion events for phone, WhatsApp and Contact Form 7. Settings live under **Settings → Consent Mode v2**.

## Autore

**Ing. Christoph Petr**: ingegnere informatico, gestionali web su misura, agenti AI e infrastrutture per PMI.
[ingchristoph.it](https://www.ingchristoph.it/chi-sono) · [LinkedIn](https://www.linkedin.com/in/ing-christoph-petr/)

## Licenza

GPL-2.0-or-later, come WordPress.
