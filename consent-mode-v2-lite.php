<?php
/**
 * Plugin Name:       Consent Mode v2 Lite
 * Plugin URI:        https://github.com/chris-86/consent-mode-v2-lite
 * Description:       Lightweight Google Consent Mode v2 for WordPress: GDPR cookie banner (Accept / Reject with equal prominence), Google Tag Manager, GA4, Google Ads and Meta Pixel loaded only after consent, ad-click attribution (gclid / fbclid / UTM) and automatic conversion events for phone, WhatsApp and Contact Form 7.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Ing. Christoph Petr
 * Author URI:        https://www.ingchristoph.it/chi-sono
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       consent-mode-v2-lite
 */

if (!defined('ABSPATH')) {
    exit;
}

final class CM2_Lite {

    const OPTION  = 'cm2_lite_settings';
    const VERSION = '1.0.0';

    /** Default settings. */
    public static function defaults(): array {
        return [
            'gtm_id'          => '',
            'ga4_id'          => '',
            'gads_id'         => '',
            'gads_label_form' => '',
            'gads_label_wa'   => '',
            'gads_label_tel'  => '',
            'meta_pixel_id'   => '',
            'banner_enabled'  => 1,
            'banner_text'     => 'Usiamo cookie tecnici e, solo con il tuo consenso, cookie di analisi e marketing (Google, Meta) per misurare le visite e l\'efficacia delle campagne.',
            'privacy_url'     => '',
            'consent_days'    => 180,
            'auto_tel'        => 1,
            'auto_wa'         => 1,
            'auto_cf7'        => 1,
        ];
    }

    public static function settings(): array {
        $saved = get_option(self::OPTION, []);
        return array_merge(self::defaults(), is_array($saved) ? $saved : []);
    }

    public static function init(): void {
        add_action('wp_head', [__CLASS__, 'render_head'], 1);
        add_action('wp_body_open', [__CLASS__, 'render_gtm_noscript'], 1);
        add_action('wp_footer', [__CLASS__, 'render_banner'], 50);
        add_action('admin_menu', [__CLASS__, 'admin_menu']);
        add_shortcode('cm2_preferences', [__CLASS__, 'shortcode_preferences']);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [__CLASS__, 'action_links']);
    }

    /* ------------------------------------------------------------------ */
    /* Front end                                                           */
    /* ------------------------------------------------------------------ */

    public static function render_head(): void {
        if (is_admin() || wp_doing_ajax() || wp_doing_cron()) {
            return;
        }
        $s = self::settings();
        $js = [
            'gtmId'       => $s['gtm_id'],
            'ga4Id'       => $s['ga4_id'],
            'gadsId'      => $s['gads_id'],
            'labelForm'   => $s['gads_label_form'],
            'labelWa'     => $s['gads_label_wa'],
            'labelTel'    => $s['gads_label_tel'],
            'metaPixelId' => $s['meta_pixel_id'],
            'consentDays' => max(1, min(365, (int) $s['consent_days'])),
            'autoTel'     => (bool) $s['auto_tel'],
            'autoWa'      => (bool) $s['auto_wa'],
            'autoCf7'     => (bool) $s['auto_cf7'],
        ];
        $primary_gtag = $s['ga4_id'] !== '' ? $s['ga4_id'] : $s['gads_id'];
        ?>
<!-- Consent Mode v2 Lite <?php echo esc_html(self::VERSION); ?> -->
<script>
window.dataLayer = window.dataLayer || [];
function gtag(){dataLayer.push(arguments);}
(function () {
  var CFG = <?php echo wp_json_encode($js, JSON_UNESCAPED_SLASHES); ?>;
  var CONSENT_KEY = 'cm2_consent';
  var ATTRIB_KEY = 'cm2_attribution';
  var ATTRIB_TTL = 30 * 24 * 60 * 60 * 1000;

  function store(key, value) { try { localStorage.setItem(key, JSON.stringify(value)); } catch (e) {} }
  function load(key) { try { return JSON.parse(localStorage.getItem(key) || 'null'); } catch (e) { return null; } }

  function savedConsent() {
    var c = load(CONSENT_KEY);
    if (!c || (c.state !== 'granted' && c.state !== 'denied')) return null;
    if (!c.ts || Date.now() - c.ts > CFG.consentDays * 86400000) return null;
    return c.state;
  }

  var consent = savedConsent();
  var state = consent === 'granted' ? 'granted' : 'denied';

  // 1) Consent Mode v2 defaults: everything denied until the visitor chooses.
  gtag('consent', 'default', {
    ad_storage: state, ad_user_data: state, ad_personalization: state, analytics_storage: state,
    functionality_storage: 'granted', security_storage: 'granted', wait_for_update: 500
  });
  gtag('set', 'ads_data_redaction', state === 'denied');
  gtag('set', 'url_passthrough', true);

  // 2) Ad-click attribution. Kept in memory for the page; persisted only with consent.
  var attribution = null;
  (function captureAttribution() {
    var saved = load(ATTRIB_KEY);
    if (saved && saved.ts && Date.now() - saved.ts < ATTRIB_TTL) attribution = saved;
    try {
      var p = new URLSearchParams(window.location.search || '');
      var gclid = p.get('gclid') || p.get('wbraid') || p.get('gbraid') || '';
      var fbclid = p.get('fbclid') || '';
      var utm = {
        source: p.get('utm_source') || '', medium: p.get('utm_medium') || '',
        campaign: p.get('utm_campaign') || '', term: p.get('utm_term') || ''
      };
      if (!gclid && !fbclid && !utm.source && !utm.campaign) return;
      var channel = 'campaign';
      if (gclid || (/google/i.test(utm.source) && /^(cpc|ppc|paid|ads)$/i.test(utm.medium))) channel = 'google_ads';
      else if (fbclid || (/(facebook|instagram|meta|fb|ig)/i.test(utm.source) && /^(cpc|paid|ads|paid_social|paidsocial)$/i.test(utm.medium))) channel = 'meta_ads';
      attribution = { ts: Date.now(), gclid: gclid, fbclid: fbclid, utm: utm, channel: channel, landing: window.location.pathname || '/' };
      if (consent === 'granted') store(ATTRIB_KEY, attribution);
    } catch (e) {}
  })();

  // 3) Meta Pixel, only after consent.
  var metaLoaded = false;
  function loadMetaPixel() {
    if (metaLoaded || !CFG.metaPixelId) return;
    metaLoaded = true;
    !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
    n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
    n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
    t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,
    document,'script','https://connect.facebook.net/en_US/fbevents.js');
    window.fbq('consent', 'grant');
    window.fbq('init', CFG.metaPixelId);
    window.fbq('track', 'PageView');
  }
  if (consent === 'granted') loadMetaPixel();

  // 4) Public API: update consent (used by the built-in banner or by your own).
  function setConsent(decision) {
    var s = decision === 'granted' ? 'granted' : 'denied';
    consent = s;
    store(CONSENT_KEY, { state: s, ts: Date.now() });
    gtag('consent', 'update', { ad_storage: s, ad_user_data: s, ad_personalization: s, analytics_storage: s });
    gtag('set', 'ads_data_redaction', s === 'denied');
    window.dataLayer.push({ event: 'cm2_consent_update', consent_state: s });
    if (s === 'granted') {
      if (attribution) store(ATTRIB_KEY, attribution);
      loadMetaPixel();
      if (window.fbq) window.fbq('consent', 'grant');
    } else {
      try { localStorage.removeItem(ATTRIB_KEY); } catch (e) {}
      if (window.fbq) window.fbq('consent', 'revoke');
    }
  }

  // 5) Public API: conversion events (form, wa, tel or any custom name).
  var sent = {};
  function track(kind, details) {
    details = details || {};
    var ref = details.ref || '';
    var path = details.page_path || window.location.pathname || '/';
    var key = kind + '|' + (ref || path);
    if (sent[key]) return;
    sent[key] = true;
    var names = { form: 'generate_lead', wa: 'contact_whatsapp', tel: 'contact_phone' };
    var ev = names[kind] || kind;
    var a = attribution || {};
    window.dataLayer.push({
      event: ev, conversion_kind: kind, ref: ref, page_path: path,
      traffic_channel: a.channel || '', gclid: a.gclid || '', fbclid: a.fbclid || '',
      utm_campaign: (a.utm && a.utm.campaign) || ''
    });
    if (CFG.ga4Id) gtag('event', ev, { page_path: path, transaction_id: ref || undefined });
    if (CFG.gadsId) {
      var label = { form: CFG.labelForm, wa: CFG.labelWa, tel: CFG.labelTel }[kind];
      if (label) gtag('event', 'conversion', { send_to: CFG.gadsId + '/' + label, transaction_id: ref || undefined });
    }
    if (window.fbq && consent === 'granted') {
      if (kind === 'form') window.fbq('track', 'Lead', { content_name: path }, ref ? { eventID: ref } : undefined);
      else if (kind === 'wa' || kind === 'tel') window.fbq('track', 'Contact', { content_name: kind + ' ' + path });
    }
  }

  window.cm2 = {
    setConsent: setConsent,
    getConsent: function () { return consent; },
    getAttribution: function () { return attribution; },
    track: track
  };

  // 6) Automatic events: tel: and WhatsApp links, Contact Form 7 submissions.
  document.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    if (!a) return;
    var href = a.getAttribute('href') || '';
    if (CFG.autoTel && /^tel:/i.test(href)) track('tel');
    else if (CFG.autoWa && /(wa\.me\/|api\.whatsapp\.com|whatsapp:\/\/)/i.test(href)) track('wa');
  }, true);
  if (CFG.autoCf7) {
    document.addEventListener('wpcf7mailsent', function (e) {
      var id = e && e.detail && e.detail.contactFormId ? 'cf7-' + e.detail.contactFormId + '-' + Date.now() : '';
      track('form', { ref: id });
    }, false);
  }
})();
</script>
<?php if ($s['gtm_id'] === '' && $primary_gtag !== '') : ?>
<script async src="https://www.googletagmanager.com/gtag/js?id=<?php echo esc_attr($primary_gtag); ?>"></script>
<script>
gtag('js', new Date());
<?php if ($s['ga4_id'] !== '') : ?>gtag('config', <?php echo wp_json_encode($s['ga4_id']); ?>);
<?php endif; ?>
<?php if ($s['gads_id'] !== '') : ?>gtag('config', <?php echo wp_json_encode($s['gads_id']); ?>);
<?php endif; ?>
</script>
<?php endif; ?>
<?php if ($s['gtm_id'] !== '') : ?>
<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
})(window,document,'script','dataLayer',<?php echo wp_json_encode($s['gtm_id']); ?>);</script>
<?php endif; ?>
        <?php
    }

    public static function render_gtm_noscript(): void {
        if (is_admin()) {
            return;
        }
        $s = self::settings();
        if ($s['gtm_id'] !== '') {
            echo '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . esc_attr($s['gtm_id']) . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>' . "\n";
        }
    }

    public static function render_banner(): void {
        if (is_admin()) {
            return;
        }
        $s = self::settings();
        if (empty($s['banner_enabled'])) {
            return;
        }
        ?>
<div id="cm2-banner" role="dialog" aria-live="polite" aria-label="<?php esc_attr_e('Cookie preferences', 'consent-mode-v2-lite'); ?>" hidden>
  <p><?php echo esc_html($s['banner_text']); ?>
  <?php if ($s['privacy_url'] !== '') : ?> <a href="<?php echo esc_url($s['privacy_url']); ?>"><?php esc_html_e('Privacy & cookie policy', 'consent-mode-v2-lite'); ?></a><?php endif; ?></p>
  <div class="cm2-actions">
    <button type="button" data-cm2="denied"><?php esc_html_e('Reject', 'consent-mode-v2-lite'); ?></button>
    <button type="button" data-cm2="granted"><?php esc_html_e('Accept', 'consent-mode-v2-lite'); ?></button>
  </div>
</div>
<style>
#cm2-banner{position:fixed;left:16px;right:16px;bottom:16px;z-index:99999;max-width:720px;margin:0 auto;padding:16px 18px;border-radius:12px;background:#0f172a;color:#e2e8f0;font:14px/1.5 system-ui,-apple-system,sans-serif;box-shadow:0 10px 30px rgba(0,0,0,.3)}
#cm2-banner p{margin:0 0 12px}#cm2-banner a{color:#7dd3fc}
#cm2-banner .cm2-actions{display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap}
#cm2-banner button{flex:1 1 140px;max-width:220px;padding:10px 16px;border-radius:8px;border:1px solid #7dd3fc;background:transparent;color:#fff;font-weight:600;cursor:pointer}
#cm2-banner button:focus-visible{outline:2px solid #fff;outline-offset:2px}
</style>
<script>
(function () {
  var b = document.getElementById('cm2-banner');
  if (!b || !window.cm2) return;
  function open() { b.hidden = false; }
  if (window.cm2.getConsent() === null) open();
  b.addEventListener('click', function (e) {
    var t = e.target.closest('[data-cm2]');
    if (!t) return;
    window.cm2.setConsent(t.getAttribute('data-cm2'));
    b.hidden = true;
  });
  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('a[href="#cm2-preferences"], .cm2-preferences');
    if (t) { e.preventDefault(); open(); }
  });
})();
</script>
        <?php
    }

    /** [cm2_preferences] → link that reopens the banner. */
    public static function shortcode_preferences($atts = []): string {
        $atts = shortcode_atts(['label' => __('Cookie preferences', 'consent-mode-v2-lite')], $atts);
        return '<a href="#cm2-preferences" class="cm2-preferences">' . esc_html($atts['label']) . '</a>';
    }

    /* ------------------------------------------------------------------ */
    /* Admin                                                               */
    /* ------------------------------------------------------------------ */

    public static function admin_menu(): void {
        add_options_page(
            __('Consent Mode v2 Lite', 'consent-mode-v2-lite'),
            __('Consent Mode v2', 'consent-mode-v2-lite'),
            'manage_options',
            'cm2-lite',
            [__CLASS__, 'render_settings_page']
        );
    }

    public static function action_links(array $links): array {
        array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=cm2-lite')) . '">' . esc_html__('Settings', 'consent-mode-v2-lite') . '</a>');
        return $links;
    }

    /** Validates and saves the settings form. Returns [type, message]. */
    private static function handle_save(): array {
        check_admin_referer('cm2_lite_save');
        $in = wp_unslash($_POST);
        $s = self::settings();

        $ids = [
            'gtm_id'  => ['/^GTM-[A-Z0-9]{4,12}$/', 'GTM-XXXXXXX'],
            'ga4_id'  => ['/^G-[A-Z0-9]{6,16}$/', 'G-XXXXXXXXXX'],
            'gads_id' => ['/^AW-[0-9]{6,14}$/', 'AW-123456789'],
        ];
        $errors = [];
        foreach ($ids as $key => [$re, $example]) {
            $v = strtoupper(trim(sanitize_text_field($in[$key] ?? '')));
            if ($v !== '' && !preg_match($re, $v)) {
                /* translators: 1: field name, 2: example value */
                $errors[] = sprintf(__('Invalid %1$s (example: %2$s).', 'consent-mode-v2-lite'), $key, $example);
                continue;
            }
            $s[$key] = $v;
        }
        foreach (['gads_label_form', 'gads_label_wa', 'gads_label_tel'] as $key) {
            $v = trim(sanitize_text_field($in[$key] ?? ''));
            if ($v !== '' && !preg_match('/^[A-Za-z0-9_-]{4,40}$/', $v)) {
                /* translators: %s: field name */
                $errors[] = sprintf(__('Invalid conversion label %s: enter only the part after "AW-XXX/".', 'consent-mode-v2-lite'), $key);
                continue;
            }
            $s[$key] = $v;
        }
        $meta = trim(sanitize_text_field($in['meta_pixel_id'] ?? ''));
        if ($meta !== '' && !preg_match('/^[0-9]{10,20}$/', $meta)) {
            $errors[] = __('Invalid Meta Pixel ID (10-20 digits).', 'consent-mode-v2-lite');
        } else {
            $s['meta_pixel_id'] = $meta;
        }

        $s['banner_enabled'] = empty($in['banner_enabled']) ? 0 : 1;
        $s['banner_text']    = sanitize_textarea_field($in['banner_text'] ?? '');
        $s['privacy_url']    = esc_url_raw(trim($in['privacy_url'] ?? ''));
        $s['consent_days']   = max(1, min(365, (int) ($in['consent_days'] ?? 180)));
        foreach (['auto_tel', 'auto_wa', 'auto_cf7'] as $key) {
            $s[$key] = empty($in[$key]) ? 0 : 1;
        }

        if ($errors) {
            return ['error', implode(' ', $errors)];
        }
        update_option(self::OPTION, $s, false);
        return ['success', __('Settings saved.', 'consent-mode-v2-lite')];
    }

    public static function render_settings_page(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to access this page.', 'consent-mode-v2-lite'));
        }
        $notice = null;
        if (isset($_POST['cm2_lite_save'])) {
            $notice = self::handle_save();
        }
        $s = self::settings();
        $text = function (string $key, string $label, string $placeholder, string $help = '') use ($s): void {
            printf(
                '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input name="%1$s" id="%1$s" type="text" class="regular-text" value="%3$s" placeholder="%4$s">%5$s</td></tr>',
                esc_attr($key), esc_html($label), esc_attr($s[$key]), esc_attr($placeholder),
                $help !== '' ? '<p class="description">' . esc_html($help) . '</p>' : ''
            );
        };
        $check = function (string $key, string $label) use ($s): void {
            printf('<label style="display:block;margin-bottom:6px"><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label>',
                esc_attr($key), checked(!empty($s[$key]), true, false), esc_html($label));
        };
        ?>
<div class="wrap">
  <h1><?php esc_html_e('Consent Mode v2 Lite', 'consent-mode-v2-lite'); ?></h1>
  <?php if ($notice) : ?>
    <div class="notice notice-<?php echo esc_attr($notice[0]); ?> is-dismissible"><p><?php echo esc_html($notice[1]); ?></p></div>
  <?php endif; ?>
  <form method="post">
    <?php wp_nonce_field('cm2_lite_save'); ?>
    <h2><?php esc_html_e('Tags', 'consent-mode-v2-lite'); ?></h2>
    <p><?php esc_html_e('Fill in only what you use. With Google Tag Manager, the events are pushed to the dataLayer and you can manage every tag from GTM.', 'consent-mode-v2-lite'); ?></p>
    <table class="form-table" role="presentation">
      <?php
      $text('gtm_id', 'Google Tag Manager', 'GTM-XXXXXXX');
      $text('ga4_id', 'Google Analytics 4', 'G-XXXXXXXXXX');
      $text('gads_id', 'Google Ads', 'AW-123456789', __('Google Ads → Goals → Conversions → Tag setup.', 'consent-mode-v2-lite'));
      $text('gads_label_form', __('Ads label: form submitted', 'consent-mode-v2-lite'), 'AbCdEfGhIjK');
      $text('gads_label_wa', __('Ads label: WhatsApp click', 'consent-mode-v2-lite'), 'AbCdEfGhIjK');
      $text('gads_label_tel', __('Ads label: phone click', 'consent-mode-v2-lite'), 'AbCdEfGhIjK');
      $text('meta_pixel_id', 'Meta Pixel', '123456789012345', __('Loaded only after the visitor accepts.', 'consent-mode-v2-lite'));
      ?>
    </table>

    <h2><?php esc_html_e('Cookie banner', 'consent-mode-v2-lite'); ?></h2>
    <table class="form-table" role="presentation">
      <tr><th scope="row"><?php esc_html_e('Banner', 'consent-mode-v2-lite'); ?></th><td>
        <?php $check('banner_enabled', __('Show the built-in banner (disable it if you use your own and call window.cm2.setConsent).', 'consent-mode-v2-lite')); ?>
      </td></tr>
      <tr><th scope="row"><label for="banner_text"><?php esc_html_e('Banner text', 'consent-mode-v2-lite'); ?></label></th><td>
        <textarea name="banner_text" id="banner_text" rows="3" class="large-text"><?php echo esc_textarea($s['banner_text']); ?></textarea>
      </td></tr>
      <?php $text('privacy_url', __('Privacy policy URL', 'consent-mode-v2-lite'), 'https://example.com/privacy'); ?>
      <tr><th scope="row"><label for="consent_days"><?php esc_html_e('Ask again after (days)', 'consent-mode-v2-lite'); ?></label></th><td>
        <input name="consent_days" id="consent_days" type="number" min="1" max="365" value="<?php echo esc_attr((string) $s['consent_days']); ?>" class="small-text">
        <p class="description"><?php esc_html_e('The Italian Data Protection Authority suggests not asking again for at least 6 months (180 days) after a choice.', 'consent-mode-v2-lite'); ?></p>
      </td></tr>
    </table>

    <h2><?php esc_html_e('Automatic conversions', 'consent-mode-v2-lite'); ?></h2>
    <table class="form-table" role="presentation">
      <tr><th scope="row"><?php esc_html_e('Track', 'consent-mode-v2-lite'); ?></th><td>
        <?php
        $check('auto_tel', __('Clicks on tel: links', 'consent-mode-v2-lite'));
        $check('auto_wa', __('Clicks on WhatsApp links (wa.me, api.whatsapp.com)', 'consent-mode-v2-lite'));
        $check('auto_cf7', __('Contact Form 7 submissions', 'consent-mode-v2-lite'));
        ?>
        <p class="description"><?php esc_html_e('Other forms: call window.cm2.track("form", { ref: "unique-id" }) after a successful submit.', 'consent-mode-v2-lite'); ?></p>
      </td></tr>
    </table>

    <p class="submit"><button type="submit" name="cm2_lite_save" value="1" class="button button-primary"><?php esc_html_e('Save settings', 'consent-mode-v2-lite'); ?></button></p>
  </form>
  <p><?php esc_html_e('Shortcode to reopen the banner (e.g. in the footer):', 'consent-mode-v2-lite'); ?> <code>[cm2_preferences]</code></p>
</div>
        <?php
    }
}

CM2_Lite::init();

register_uninstall_hook(__FILE__, 'cm2_lite_uninstall');
function cm2_lite_uninstall(): void {
    delete_option(CM2_Lite::OPTION);
}
