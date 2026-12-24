<?php
/*
dj_plugin_name: Djebel UTM
dj_plugin_uri: https://djebel.com/plugins/djebel-utm
dj_description: Automatically appends utm_source (and optional medium/campaign) to outgoing external links for traffic attribution.
dj_version: 1.0.0
dj_load_priority: 20
dj_tags: utm, analytics, links, tracking, attribution
dj_stable_version: 1.0.0
dj_min_php_ver: 7.4
dj_min_dj_app_ver: 1.0.0
dj_tested_with_dj_app_ver: 1.0.0
dj_author_name: Svetoslav Marinov (Slavi)
dj_company_name: Orbisius
dj_author_uri: https://orbisius.com
dj_text_domain: djebel-utm
dj_license: gpl2
*/

$obj = Djebel_Plugin_Utm::getInstance();
Dj_App_Hooks::addAction('app.core.init', [$obj, 'init']);

class Djebel_Plugin_Utm
{
    private $plugin_id = 'djebel-utm';
    private $site_host = '';
    private $source = '';
    private $medium = '';
    private $campaign = '';
    private $process_internal = 0;
    private $overwrite_existing = 0;

    public static function getInstance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }

    public function init()
    {
        // Run a touch earlier than the external-links pass; both edit different parts of the tag
        Dj_App_Hooks::addFilter('app.page.full_content', [$this, 'processContent'], 90);
    }

    /**
     * Appends utm params to outgoing links in the full page HTML
     * @param string $buff
     * @return string
     */
    public function processContent($buff)
    {
        if (empty($buff)) {
            return $buff;
        }

        // Config gate before any buffer work — a disabled plugin does nothing.
        $options_obj = Dj_App_Options::getInstance();
        $is_disabled = $options_obj->isDisabled('plugins.djebel-utm.enabled');

        if ($is_disabled) {
            return $buff;
        }

        $site_host = $this->getSiteHost();

        if (empty($site_host)) {
            return $buff;
        }

        // Most expensive guard LAST: a full-buffer scan, only once we know we'd act.
        if (strpos($buff, 'http') === false) {
            return $buff;
        }

        $source = $options_obj->get('plugins.djebel-utm.source', $site_host);
        $this->source = $source;

        $medium = $options_obj->get('plugins.djebel-utm.medium', '');
        $this->medium = $medium;

        $campaign = $options_obj->get('plugins.djebel-utm.campaign', '');
        $this->campaign = $campaign;

        $process_internal = $options_obj->get('plugins.djebel-utm.process_internal', 0);
        $this->process_internal = $process_internal;

        $overwrite_existing = $options_obj->get('plugins.djebel-utm.overwrite_existing', 0);
        $this->overwrite_existing = $overwrite_existing;

        // Match a full <a …> open tag whose href is an absolute http(s) URL, capturing that URL
        // (group 1); only absolute http(s) links match, so relative / internal links never enter
        // the callback. The whole tag is captured so the callback can also stamp a marker class.
        $buff = preg_replace_callback('#<a\s[^>]*?href\s*=[\s"\']*(https?://[^"\'>\s]+)[^>]*>#si', [$this, 'processLink'], $buff);

        return $buff;
    }

    /**
     * Appends utm params to a single outgoing link's href
     * @param array $matches
     * @return string
     */
    public function processLink($matches)
    {
        $fragment = $matches[0];
        $href = $matches[1];
        $parsed = parse_url($href);

        if (empty($parsed['host'])) {
            return $fragment;
        }

        $host = strtolower($parsed['host']);
        $host = preg_replace('#^www\.#', '', $host);

        // External links only, unless internal processing is explicitly enabled
        if ($host == $this->site_host && empty($this->process_internal)) {
            return $fragment;
        }

        $query_params = [];

        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $query_params);
        }

        // A link that already carries utm_source is left alone unless overwrite is on
        if (!empty($query_params['utm_source']) && empty($this->overwrite_existing)) {
            return $fragment;
        }

        $ctx = [
            'href' => $href,
            'host' => $host,
        ];

        $process = Dj_App_Hooks::applyFilter('app.plugin.utm.process_url', true, $ctx);

        if (empty($process)) {
            return $fragment;
        }

        $query_params['utm_source'] = $this->source;

        if (!empty($this->medium)) {
            $query_params['utm_medium'] = $this->medium;
        }

        if (!empty($this->campaign)) {
            $query_params['utm_campaign'] = $this->campaign;
        }

        $new_query = http_build_query($query_params);
        $new_url = $this->buildUrl($parsed, $new_query);
        $fragment = str_replace($href, $new_url, $fragment);

        // Stamp a marker class so utm-tagged links are identifiable in CSS / QA.
        // Merge into an existing class attr, or insert one right after the opening <a.
        $marker_class = 'djebel-plugin-utm-link';

        if (stripos($fragment, ' class=') === false) {
            // `<a\s` — the opening tag + one whitespace; insert our class right after it (first match only)
            $fragment = preg_replace('#(<a\s)#i', '$1class="' . $marker_class . '" ', $fragment, 1);
        } elseif (stripos($fragment, $marker_class) === false) {
            // `class="…"` / `class='…'` — capture the quote + value + close quote, append our marker inside
            $fragment = preg_replace('#(class\s*=\s*[\'"])([^\'"]*)([\'"])#i', '$1$2 ' . $marker_class . '$3', $fragment);
        }

        return $fragment;
    }

    /**
     * Rebuilds a URL from parse_url() parts with a fresh query string
     * @param array $parsed parse_url() result
     * @param string $query already-encoded query string
     * @return string
     */
    public function buildUrl($parsed, $query)
    {
        $scheme = empty($parsed['scheme']) ? 'https' : $parsed['scheme'];
        $host = empty($parsed['host']) ? '' : $parsed['host'];
        $port = empty($parsed['port']) ? '' : ':' . $parsed['port'];
        $url_segment = empty($parsed['path']) ? '' : $parsed['path'];
        $fragment = empty($parsed['fragment']) ? '' : '#' . $parsed['fragment'];

        $url = $scheme . '://' . $host . $port . $url_segment;
        $url .= '?' . $query;
        $url .= $fragment;

        return $url;
    }

    /**
     * Current site host (from SERVER_NAME) without port or www prefix (cached)
     * @return string
     */
    public function getSiteHost()
    {
        if (!empty($this->site_host)) {
            return $this->site_host;
        }

        $req_obj = Dj_App_Request::getInstance();
        $host = $req_obj->getHost();

        if (empty($host)) {
            return '';
        }

        $host = strtolower($host);

        // Drop a port if the host header carried one
        $port_pos = strpos($host, ':');

        if ($port_pos !== false) {
            $host = substr($host, 0, $port_pos);
        }

        $host = preg_replace('#^www\.#', '', $host);
        $this->site_host = $host;

        return $this->site_host;
    }
}
