<?php

namespace Tempel;

final class Style_Guide
{
    public const OPTION = 'tempel_style_guide';
    private const MAX_STYLESHEETS = 12;
    private const MAX_CSS_BYTES = 750000;

    public function __construct()
    {
        add_action('admin_post_tempel_style_guide_scan', array($this, 'handle_scan'));
    }

    public static function result(): array
    {
        $result = get_option(self::OPTION, array());
        return is_array($result) ? $result : array();
    }

    public function handle_scan(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Je hebt geen toestemming om de styleguide te scannen.', 'tempel-settings'));
        check_admin_referer('tempel_style_guide_scan');

        $result = $this->scan();
        update_option(self::OPTION, $result, false);
        wp_safe_redirect(add_query_arg(array('page' => 'tempel-style-guide', 'scanned' => '1'), admin_url('admin.php')));
        exit;
    }

    private function scan(): array
    {
        $page_url = home_url('/');
        $response = wp_safe_remote_get($page_url, array('timeout' => 10, 'redirection' => 3, 'user-agent' => 'Tempel Styleguide Scanner/' . TEMPEL_SETTINGS_VERSION));
        $html = !is_wp_error($response) && wp_remote_retrieve_response_code($response) < 400 ? (string) wp_remote_retrieve_body($response) : '';
        $style_urls = $this->stylesheet_urls($html);
        $theme_urls = array_unique(array_filter(array(get_stylesheet_uri(), get_template_directory_uri() . '/style.css')));
        $style_urls = array_values(array_unique(array_merge($theme_urls, $style_urls)));

        $css = '';
        $sources = array();
        foreach (array_slice($style_urls, 0, self::MAX_STYLESHEETS) as $url) {
            if (!$this->is_local_url($url) || strlen($css) >= self::MAX_CSS_BYTES) continue;
            $css_response = wp_safe_remote_get($url, array('timeout' => 8, 'redirection' => 2, 'limit_response_size' => self::MAX_CSS_BYTES - strlen($css), 'user-agent' => 'Tempel Styleguide Scanner/' . TEMPEL_SETTINGS_VERSION));
            if (is_wp_error($css_response) || wp_remote_retrieve_response_code($css_response) >= 400) continue;
            $body = (string) wp_remote_retrieve_body($css_response);
            if ($body === '') continue;
            $css .= "\n" . $body;
            $sources[] = esc_url_raw($url);
        }

        return array(
            'scanned_at' => current_time('mysql'),
            'page_url' => esc_url_raw($page_url),
            'stylesheets' => $sources,
            'colors' => array_slice(array_values(array_filter($this->tokens($css, '/(?:#[0-9a-f]{3,8}\b|rgba?\([^)]*\)|hsla?\([^)]*\))/i', 12), static fn(array $item): bool => !preg_match('/rgba?\([^)]*,\s*0(?:\.0+)?\s*\)$/i', (string) $item['value']))), 0, 8),
            'fonts' => array_slice(array_values(array_filter($this->declaration_values($css, 'font-family', 10), static fn(array $item): bool => !preg_match('/(?:icon|dashicon|fontawesome|swiper)/i', (string) $item['value']) && !preg_match('/^\s*(?:monospace(?:\s*,\s*monospace)?|serif)\s*$/i', (string) $item['value']))), 0, 3),
            'font_sizes' => $this->declaration_values($css, 'font-size', 6),
            'radii' => $this->declaration_values($css, 'border-radius', 5),
            'shadows' => $this->declaration_values($css, 'box-shadow', 4),
            'spacing' => $this->spacing_tokens($css),
            'buttons' => $this->html_components($html, 'button'),
            'headings' => $this->html_components($html, 'heading'),
            'images' => $this->image_patterns($html),
            'forms' => $this->form_patterns($html),
            'navigation' => $this->navigation_patterns($html),
            'cards' => $this->card_patterns($html),
            'layout' => $this->layout_patterns($css),
            'css_bytes' => strlen($css),
        );
    }

    private function stylesheet_urls(string $html): array
    {
        if ($html === '' || !class_exists('DOMDocument')) return array();
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        $urls = array();
        foreach ($dom->getElementsByTagName('link') as $link) {
            if (stripos((string) $link->getAttribute('rel'), 'stylesheet') === false) continue;
            $url = $this->absolute_url((string) $link->getAttribute('href'));
            if ($url !== '') $urls[] = $url;
        }
        return $urls;
    }

    private function absolute_url(string $url): string
    {
        $url = html_entity_decode(trim($url), ENT_QUOTES, 'UTF-8');
        if ($url === '') return '';
        if (str_starts_with($url, '//')) return (is_ssl() ? 'https:' : 'http:') . $url;
        if (preg_match('#^https?://#i', $url)) return $url;
        return home_url('/' . ltrim($url, '/'));
    }

    private function is_local_url(string $url): bool
    {
        $home = wp_parse_url(home_url('/'));
        $target = wp_parse_url($url);
        return is_array($home) && is_array($target) && in_array(strtolower((string) ($target['scheme'] ?? '')), array('http', 'https'), true) && strtolower((string) ($home['host'] ?? '')) === strtolower((string) ($target['host'] ?? ''));
    }

    private function tokens(string $css, string $pattern, int $limit): array
    {
        preg_match_all($pattern, preg_replace('#/\*.*?\*/#s', '', $css), $matches);
        $values = array_map(static fn(string $value): string => strtolower(trim($value)), $matches[0] ?? array());
        return $this->rank($values, $limit);
    }

    private function declaration_values(string $css, string $property, int $limit): array
    {
        preg_match_all('/(?:^|[;{])\s*' . preg_quote($property, '/') . '\s*:\s*([^;}{]+)/i', preg_replace('#/\*.*?\*/#s', '', $css), $matches);
        $values = array_map(static function (string $value): string {
            return trim(preg_replace('/\s*!important\s*$/i', '', $value));
        }, $matches[1] ?? array());
        $values = array_filter($values, static fn(string $value): bool => $value !== '' && !in_array(strtolower($value), array('0', 'inherit', 'initial', 'unset', 'none'), true) && !str_contains($value, 'var('));
        return $this->rank($values, $limit);
    }

    private function spacing_tokens(string $css): array
    {
        preg_match_all('/(?:margin|padding|gap)(?:-[a-z]+)?\s*:\s*([^;}{]+)/i', preg_replace('#/\*.*?\*/#s', '', $css), $matches);
        $values = array();
        foreach ($matches[1] ?? array() as $group) {
            preg_match_all('/(?:^|\s)(-?(?:\d*\.)?\d+)(px|rem|em)(?=\s|$)/i', trim($group), $tokens, PREG_SET_ORDER);
            foreach ($tokens as $token) if ((float) $token[1] > 0) $values[] = $token[1] . strtolower($token[2]);
        }
        return $this->rank($values, 7);
    }

    private function html_components(string $html, string $type): array
    {
        if ($html === '' || !class_exists('DOMDocument')) return array();
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        $items = array();
        $tags = $type === 'heading' ? array('h1', 'h2', 'h3', 'h4') : array('button', 'a', 'input');
        foreach ($tags as $tag) {
            foreach ($dom->getElementsByTagName($tag) as $node) {
                $class = trim((string) $node->getAttribute('class'));
                if ($type === 'button' && $tag !== 'button' && !preg_match('/(?:^|\s)(?:btn|button)(?:\s|--|__|$)/i', $class)) continue;
                $label = trim(wp_strip_all_tags($tag === 'input' ? (string) $node->getAttribute('value') : (string) $node->textContent));
                $key = strtolower($tag . '|' . $class);
                if (isset($items[$key])) continue;
                $short_label = function_exists('mb_substr') ? mb_substr($label, 0, 80) : substr($label, 0, 80);
                $items[$key] = array('tag' => $tag, 'class' => sanitize_text_field($class), 'label' => sanitize_text_field($short_label));
                if (count($items) >= 6) break 2;
            }
        }
        return array_values($items);
    }

    private function image_patterns(string $html): array
    {
        $dom = $this->dom($html);
        if (!$dom) return array('count' => 0, 'logo' => '', 'examples' => array(), 'ratios' => array());
        $examples = array();
        $ratios = array();
        $logo = '';
        foreach ($dom->getElementsByTagName('img') as $image) {
            $src = $this->absolute_url((string) ($image->getAttribute('src') ?: $image->getAttribute('data-src')));
            if ($src === '' || !$this->is_local_url($src)) continue;
            $class_and_alt = strtolower((string) $image->getAttribute('class') . ' ' . (string) $image->getAttribute('alt'));
            if ($logo === '' && str_contains($class_and_alt, 'logo')) $logo = esc_url_raw($src);
            if (count($examples) < 4) $examples[] = esc_url_raw($src);
            $width = (int) $image->getAttribute('width');
            $height = (int) $image->getAttribute('height');
            if ($width > 0 && $height > 0) {
                $ratio = $width / $height;
                $ratios[] = $ratio > 1.45 ? __('Liggend', 'tempel-settings') : ($ratio < .8 ? __('Staand', 'tempel-settings') : __('Vierkant', 'tempel-settings'));
            }
        }
        return array('count' => $dom->getElementsByTagName('img')->length, 'logo' => $logo, 'examples' => array_values(array_unique($examples)), 'ratios' => $this->rank($ratios, 3));
    }

    private function form_patterns(string $html): array
    {
        $dom = $this->dom($html);
        if (!$dom) return array('count' => 0, 'types' => array());
        $types = array();
        foreach ($dom->getElementsByTagName('input') as $input) {
            $type = strtolower((string) ($input->getAttribute('type') ?: 'text'));
            if (!in_array($type, array('hidden', 'submit', 'button'), true)) $types[] = sanitize_key($type);
        }
        foreach (array('textarea', 'select') as $tag) for ($i = 0; $i < $dom->getElementsByTagName($tag)->length; $i++) $types[] = $tag;
        return array('count' => $dom->getElementsByTagName('form')->length, 'types' => $this->rank($types, 6));
    }

    private function navigation_patterns(string $html): array
    {
        $dom = $this->dom($html);
        if (!$dom) return array('count' => 0, 'items' => 0, 'classes' => array());
        $classes = array();
        $items = 0;
        foreach ($dom->getElementsByTagName('nav') as $nav) {
            $class = trim((string) $nav->getAttribute('class'));
            if ($class !== '') $classes[] = sanitize_text_field($class);
            $items += $nav->getElementsByTagName('a')->length;
        }
        return array('count' => $dom->getElementsByTagName('nav')->length, 'items' => $items, 'classes' => array_slice(array_values(array_unique($classes)), 0, 4));
    }

    private function card_patterns(string $html): array
    {
        $dom = $this->dom($html);
        if (!$dom) return array();
        $items = array();
        $xpath = new \DOMXPath($dom);
        foreach ($xpath->query('//*[@class]') ?: array() as $node) {
            $class = trim((string) $node->getAttribute('class'));
            if (!preg_match('/(?:^|[\s_-])(?:card|tile|teaser|item)(?:[\s_-]|$)/i', $class)) continue;
            if (preg_match('/(?:^|\s)menu-item(?:\s|$|-)/i', $class)) continue;
            $key = strtolower($node->nodeName . '|' . $class);
            if (!isset($items[$key])) $items[$key] = array('tag' => $node->nodeName, 'class' => sanitize_text_field($class));
            if (count($items) >= 5) break;
        }
        return array_values($items);
    }

    private function layout_patterns(string $css): array
    {
        preg_match_all('/@media[^\{]*(?:min|max)-width\s*:\s*([^\)]+)/i', $css, $breakpoints);
        preg_match_all('/display\s*:\s*(grid|flex)\b/i', $css, $layouts);
        return array(
            'widths' => $this->declaration_values($css, 'max-width', 5),
            'breakpoints' => $this->rank(array_map('trim', $breakpoints[1] ?? array()), 5),
            'layouts' => $this->rank(array_map('strtolower', $layouts[1] ?? array()), 2),
        );
    }

    private function dom(string $html): ?\DOMDocument
    {
        if ($html === '' || !class_exists('DOMDocument')) return null;
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML($html);
        libxml_clear_errors();
        return $loaded ? $dom : null;
    }

    private function rank(array $values, int $limit): array
    {
        $values = array_values(array_filter(array_map('strval', $values), static fn(string $value): bool => $value !== ''));
        $counts = array_count_values($values);
        arsort($counts);
        return array_slice(array_map(static fn(string $value, int $count): array => array('value' => $value, 'count' => $count), array_keys($counts), array_values($counts)), 0, $limit);
    }
}
