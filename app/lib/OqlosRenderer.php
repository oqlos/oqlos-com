<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Site;

/**
 * Deterministic HTML5 renderer for validated dsllm.oqlos-page/2 profiles.
 */
final class OqlosRenderer
{
    /**
     * Pure HTML escaping: encodes double/single quotes, angle brackets and
     * ampersands, substituting invalid UTF-8 byte sequences (never returns
     * an empty string for malformed input).
     */
    public static function escapeHtml(string $value): string
    {
        return self::h($value);
    }

    private static function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function t(string $value): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', strip_tags($value)));
    }

    /**
     * Pure title normalizer: collapses every ASCII whitespace run
     * (space, tab, CR, LF, VT, FF) to a single space, trims both ends and
     * truncates the result cleanly to at most $maxLen characters without
     * ever splitting a multi-byte UTF-8 character, re-trimming any trailing
     * space left by the cut. A negative $maxLen is clamped to 0.
     */
    public static function normalizeTitle(string $title, int $maxLen = 120): string
    {
        $title = trim((string)preg_replace('/[ \t\n\r\v\f]+/', ' ', $title));
        $maxLen = max(0, $maxLen);
        if (strlen($title) > $maxLen && preg_match('/^.{0,' . $maxLen . '}/us', $title, $m)) {
            $title = $m[0];
        }
        return rtrim($title, ' ');
    }

    /**
     * Pure plain-text meta description (max 160 characters) assembled from
     * the profile brand tagline extended with the hero lead: HTML tags are
     * stripped, every whitespace run collapses to a single space, both ends
     * are trimmed and the result is truncated cleanly to at most 160
     * characters without ever splitting a multi-byte UTF-8 character.
     */
    public static function renderMetaDescription(array $profile): string
    {
        $p = OqlosPageDsl::validate($profile);

        $tagline = self::t((string)($p['brand']['tagline'] ?? ''));
        $lead = self::t((string)($p['hero']['lead'] ?? ''));

        $description = $tagline;
        if ($lead !== '' && $lead !== $tagline) {
            $description = $description === '' ? $lead : $description . ' ' . $lead;
        }

        return self::normalizeTitle($description, 160);
    }

    /**
     * Pure normalized plain-text heading without HTML tags: the brand
     * name joined with the brand domain through an em dash separator.
     * HTML tags are stripped, every whitespace run collapses to a single
     * space and both ends are trimmed in each part, so untrusted profile
     * input can never smuggle markup into the heading.
     */
    public static function formatSummaryHeading(array $profile): string
    {
        $p = OqlosPageDsl::validate($profile);
        $brand = $p['brand'];

        return self::t((string)$brand['name']) . ' — ' . self::t((string)$brand['domain']);
    }

    /**
     * Plain UTF-8 text summary without HTML tags: brand domain, tagline,
     * and every enabled B2B package with its price.
     */
    public static function renderTextSummary(array $profile): string
    {
        $p = OqlosPageDsl::validate($profile);
        $brand = $p['brand'];

        $lines = [
            self::t((string)$brand['name']) . ' — ' . self::t((string)$brand['domain']),
            self::t((string)$brand['tagline']),
            'Pakiety B2B:',
        ];
        foreach ($p['packages'] as $pkg) {
            if (empty($pkg['enabled'])) {
                continue;
            }
            $lines[] = '- ' . self::t((string)$pkg['name']) . ': ' . self::t((string)$pkg['price']);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * llms.txt (llmstxt.org) markdown summary for LLM crawlers: H1 brand
     * heading with the canonical domain, a blockquote tagline and one list
     * entry per enabled B2B package with price, unit and order URL.
     */
    public static function renderLlmsTxt(array $profile): string
    {
        $p = OqlosPageDsl::validate($profile);
        $brand = $p['brand'];

        $lines = [
            '# ' . self::t((string)$brand['name']) . ' — ' . self::t((string)$brand['domain']),
            '',
            '> ' . self::t((string)$brand['tagline']),
            '',
            '## Pakiety B2B',
            '',
        ];
        foreach ($p['packages'] as $pkg) {
            if (empty($pkg['enabled'])) {
                continue;
            }
            $lines[] = '- [' . self::t((string)$pkg['name']) . '](' . (string)$pkg['ctaHref'] . '): '
                . self::t((string)$pkg['price']) . ' ' . self::t((string)$pkg['unit'])
                . ' — ' . self::t((string)$pkg['summary']);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Pure robots.txt for the given domain: every crawler may fetch the
     * whole site except /admin/, plus the sitemap URL. The domain is
     * sanitized down to a bare lowercase hostname (scheme, port, path,
     * whitespace and any other characters are dropped) so untrusted input
     * can never inject extra directives or control characters.
     */
    public static function renderRobotsTxt(string $domain): string
    {
        $host = strtolower(trim($domain));
        $host = (string)preg_replace('#^[a-z][a-z0-9+.\-]*://#i', '', $host);
        $host = (string)preg_replace('/[^a-z0-9.\-].*$/s', '', $host);

        return "User-agent: *\n"
            . "Allow: /\n"
            . "Disallow: /admin/\n"
            . "Sitemap: https://{$host}/sitemap.xml\n";
    }

    /**
     * Pure RFC 9116 security.txt for the given domain: fixed security
     * contact and preferred languages plus a sanitized canonical URL and
     * policy URL. The domain is sanitized down to a bare lowercase hostname
     * (scheme, port, path, whitespace and any other characters are dropped)
     * so untrusted input can never inject extra directives, newlines or
     * control characters.
     */
    public static function renderSecurityTxt(string $domain): string
    {
        $host = strtolower(trim($domain));
        $host = (string)preg_replace('#^[a-z][a-z0-9+.\-]*://#i', '', $host);
        $host = (string)preg_replace('/[^a-z0-9.\-].*$/s', '', $host);

        return "Contact: mailto:security@oqlos.com\n"
            . "Preferred-Languages: pl, en\n"
            . "Canonical: https://{$host}/.well-known/security.txt\n"
            . "Policy: https://{$host}/legal/privacy.html\n";
    }

    /**
     * Pure canonical https:// URL for the given domain and path: the
     * domain is sanitized down to a bare lowercase hostname (scheme,
     * port, path, whitespace and any other characters are dropped)
     * exactly like renderRobotsTxt, while the path is normalized to
     * exactly one leading slash. Paths carrying control characters
     * (0x00-0x1F, 0x7F) or dot-dot traversal segments are rejected by
     * falling back to the root path, so untrusted input can never
     * smuggle another origin, header breaks or directory traversal
     * into the canonical URL.
     */
    public static function canonicalUrl(string $domain, string $path = '/'): string
    {
        $host = strtolower(trim($domain));
        $host = (string)preg_replace('#^[a-z][a-z0-9+.\-]*://#i', '', $host);
        $host = (string)preg_replace('/[^a-z0-9.\-].*$/s', '', $host);

        $path = '/' . ltrim($path, '/');
        if (preg_match('/[\x00-\x1f\x7f]/', $path) || preg_match('#(?:^|/)\.\.(?:/|$)#', $path)) {
            $path = '/';
        }

        return 'https://' . $host . $path;
    }

    public static function render(array $profile): string
    {
        $p = OqlosPageDsl::validate($profile);
        $theme = $p['theme'];
        $brand = $p['brand'];
        $hero = $p['hero'];

        $vars = $theme === 'light'
            ? '--bg:#f8fafc;--surface:#ffffff;--surface-2:#f1f5f9;--text:#0f172a;--muted:#475569;--border:#cbd5e1;--accent:#0284c7;--accent-2:#0f766e;'
            : '--bg:#090d16;--surface:#111827;--surface-2:#1e293b;--text:#f8fafc;--muted:#94a3b8;--border:rgba(148,163,184,0.22);--accent:#38bdf8;--accent-2:#2dd4bf;';
        $pad = $theme === 'compact' ? '2rem' : '3.5rem';

        $navHtml = '';
        foreach ($p['nav'] as $link) {
            $ext = str_starts_with($link['href'], 'https://') ? ' target="_blank" rel="noopener noreferrer"' : '';
            $navHtml .= '<a href="' . self::h($link['href']) . '"' . $ext . '>' . self::h($link['label']) . '</a>';
        }

        $sectionsHtml = '';
        foreach ($p['sections'] as $sec) {
            if (!$sec['visible']) {
                continue;
            }
            if ($sec['id'] === 'offer') {
                $pkgCards = '';
                foreach ($p['packages'] as $pkg) {
                    if (!$pkg['enabled']) {
                        continue;
                    }
                    $cls = $pkg['featured'] ? 'card price-card featured' : 'card price-card';
                    $badge = $pkg['featured'] ? '<span class="tag tag-featured">Polecane</span>' : '<span class="tag">' . self::h($pkg['id']) . '</span>';
                    $feats = '';
                    foreach ($pkg['features'] as $feat) {
                        $feats .= '<li>' . self::h($feat) . '</li>';
                    }
                    $btnCls = $pkg['featured'] ? 'btn btn-primary btn-block' : 'btn btn-secondary btn-block';
                    $pkgCards .= '<article class="' . $cls . '">'
                        . '<div class="card-top">' . $badge . '</div>'
                        . '<h3>' . self::h($pkg['name']) . '</h3>'
                        . '<div class="price-row"><strong class="price" data-offer-price="' . self::h($pkg['id']) . '" data-offer-format="compact">' . self::h($pkg['price']) . '</strong> <span class="unit">' . self::h($pkg['unit']) . '</span></div>'
                        . '<p>' . self::h($pkg['summary']) . '</p>'
                        . '<ul class="feat-list">' . $feats . '</ul>'
                        . '<div class="pkg-actions">'
                        . '<a class="' . $btnCls . '" href="' . self::h($pkg['ctaHref']) . '">' . self::h($pkg['ctaLabel']) . '</a>'
                        . '<a class="b2b-link" href="mailto:info@prototypowanie.pl?subject=' . rawurlencode('OqlOS B2B: ' . $pkg['name']) . '">Zapytanie B2B / wycena &rarr;</a>'
                        . '</div>'
                        . '</article>';
                }
                $sectionsHtml .= '<section id="offer" class="band">'
                    . '<h2>' . self::h($sec['title']) . '</h2>'
                    . '<div class="grid offer-grid">' . $pkgCards . '</div>'
                    . '</section>';
                continue;
            }
            $cards = '';
            foreach ($sec['items'] as $item) {
                $cards .= '<article class="card">'
                    . '<div class="card-top"><span class="tag">' . self::h($item['tag']) . '</span></div>'
                    . '<h3><a href="' . self::h($item['href']) . '" target="_blank" rel="noopener noreferrer">' . self::h($item['name']) . '</a></h3>'
                    . '<p>' . self::h($item['summary']) . '</p>'
                    . '</article>';
            }
            $sectionsHtml .= '<section id="' . self::h($sec['id']) . '" class="band">'
                . '<h2>' . self::h($sec['title']) . '</h2>'
                . '<div class="grid">' . $cards . '</div>'
                . '</section>';
        }

        $marker = '<!-- oqlos-dsl schema=' . self::h($p['schema']) . ' rev=' . (int)$p['revision'] . ' theme=' . self::h($theme) . ' -->';

        $offersLd = [];
        foreach ($p['packages'] as $pkg) {
            if (empty($pkg['enabled'])) {
                continue;
            }
            $item = [
                '@type' => 'Offer',
                'name' => (string)$pkg['name'],
                'description' => (string)$pkg['summary'],
                'url' => (string)$pkg['ctaHref'],
                'priceCurrency' => 'PLN',
            ];
            if (!empty($pkg['price']) && preg_match('/^([\d\s]+)\s*PLN$/u', (string)$pkg['price'], $pm)) {
                $item['price'] = preg_replace('/\s+/', '', $pm[1]);
            }
            $offersLd[] = $item;
        }
        $jsonLd = json_encode([
            '@context' => 'https://schema.org',
            '@graph' => [
                [
                    '@type' => 'Organization',
                    'name' => (string)$brand['name'],
                    'url' => 'https://' . (string)$brand['domain'] . '/',
                    'description' => (string)$brand['tagline'],
                ],
                [
                    '@type' => 'OfferCatalog',
                    'name' => (string)$brand['name'] . ' B2B Offer',
                    'url' => 'https://user.oqlos.com/',
                    'itemListElement' => $offersLd,
                ],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?: '{}';

        return '<!DOCTYPE html>' . "\n"
            . '<html lang="pl">' . "\n"
            . '<head>' . "\n"
            . '<meta charset="UTF-8">' . "\n"
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">' . "\n"
            . '<title>' . self::h($brand['name'] . ' — ' . $brand['domain']) . '</title>' . "\n"
            . '<meta name="description" content="' . self::h($brand['tagline']) . '">' . "\n"
            . '<link rel="canonical" href="https://' . self::h($brand['domain']) . '/">' . "\n"
            . '<meta property="og:type" content="website">' . "\n"
            . '<meta property="og:url" content="https://' . self::h($brand['domain']) . '/">' . "\n"
            . '<meta property="og:title" content="' . self::h($brand['name'] . ' — ' . $brand['domain']) . '">' . "\n"
            . '<meta property="og:description" content="' . self::h($brand['tagline']) . '">' . "\n"
            . '<style>'
            . ':root{' . $vars . '}'
            . '*{box-sizing:border-box}'
            . 'body{margin:0;background:var(--bg);color:var(--text);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;line-height:1.6}'
            . 'a{color:var(--accent);text-decoration:none}a:hover{text-decoration:underline}'
            . '.wrap{max-width:1120px;margin:0 auto;padding:0 1.25rem}'
            . 'header{border-bottom:1px solid var(--border);background:var(--surface)}'
            . '.bar{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:1rem;padding:1rem 0}'
            . '.brand{font-weight:700;font-size:1.15rem;color:var(--text);letter-spacing:-0.01em}'
            . '.brand span{color:var(--accent);font-weight:600;margin-left:.4rem;font-size:.9rem}'
            . 'nav{display:flex;flex-wrap:wrap;gap:1.1rem;font-size:.95rem}'
            . '.hero{padding:' . $pad . ' 0;border-bottom:1px solid var(--border)}'
            . '.eyebrow{display:inline-block;font-size:.82rem;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:var(--accent-2);margin-bottom:.75rem}'
            . 'h1{font-size:clamp(1.85rem,3.6vw,2.85rem);line-height:1.15;margin:0 0 1rem;max-width:24ch}'
            . '.lead{color:var(--muted);font-size:1.1rem;max-width:66ch;margin:0 0 1.75rem}'
            . '.actions{display:flex;flex-wrap:wrap;gap:.85rem}'
            . '.btn{display:inline-block;padding:.72rem 1.25rem;border-radius:8px;font-weight:600;border:1px solid var(--border);text-align:center}'
            . '.btn-primary{background:var(--accent);color:#06121e;border-color:transparent}'
            . '.btn-secondary{background:var(--surface-2);color:var(--text)}'
            . '.btn-block{display:block;width:100%}'
            . '.band{padding:2.5rem 0;border-bottom:1px solid var(--border)}'
            . '.band h2{margin:0 0 1.25rem;font-size:1.45rem}'
            . '.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:1rem}'
            . '.offer-grid{grid-template-columns:repeat(auto-fit,minmax(250px,1fr))}'
            . '.card{background:var(--surface);border:1px solid var(--border);border-radius:10px;padding:1.15rem;display:flex;flex-direction:column}'
            . '.card.featured{border-color:var(--accent);box-shadow:0 0 0 1px var(--accent)}'
            . '.card h3{margin:.45rem 0 .45rem;font-size:1.05rem}'
            . '.card p{margin:0;color:var(--muted);font-size:.94rem}'
            . '.price-row{margin:.25rem 0 .65rem}'
            . '.price{font-size:1.55rem;color:var(--text)}'
            . '.unit{font-size:.86rem;color:var(--muted)}'
            . '.feat-list{margin:.85rem 0 1.15rem;padding-left:1.15rem;color:var(--muted);font-size:.9rem;flex:1}'
            . '.feat-list li{margin-bottom:.35rem}'
            . '.pkg-actions{display:flex;flex-direction:column;gap:.5rem;margin-top:auto}'
            . '.b2b-link{font-size:.84rem;text-align:center;color:var(--muted)}'
            . '.tag{display:inline-block;font-size:.75rem;font-weight:600;padding:.18rem .5rem;border-radius:999px;background:var(--surface-2);color:var(--accent-2);border:1px solid var(--border)}'
            . '.tag-featured{background:var(--accent);color:#06121e;border-color:transparent}'
            . 'footer{padding:2rem 0;color:var(--muted);font-size:.9rem}'
            . '.foot{display:flex;flex-wrap:wrap;justify-content:space-between;gap:1rem}'
            . '.foot-links{display:flex;flex-wrap:wrap;gap:1rem}'
            . '</style>' . "\n"
            . '<script type="application/ld+json">' . $jsonLd . '</script>' . "\n"
            . '</head>' . "\n"
            . '<body>' . "\n"
            . $marker . "\n"
            . '<header><div class="wrap bar">'
            . '<a class="brand" href="/">' . self::h($brand['name']) . '<span>' . self::h($brand['domain']) . '</span></a>'
            . '<nav aria-label="Główna nawigacja">' . $navHtml . '</nav>'
            . '</div></header>' . "\n"
            . '<main class="wrap">' . "\n"
            . '<section class="hero">'
            . '<span class="eyebrow">' . self::h($hero['eyebrow']) . '</span>'
            . '<h1>' . self::h($hero['title']) . '</h1>'
            . '<p class="lead">' . self::h($hero['lead']) . '</p>'
            . '<div class="actions">'
            . '<a class="btn btn-primary" href="' . self::h($hero['primaryCta']['href']) . '">' . self::h($hero['primaryCta']['label']) . '</a>'
            . '<a class="btn btn-secondary" href="' . self::h($hero['secondaryCta']['href']) . '" target="_blank" rel="noopener noreferrer">' . self::h($hero['secondaryCta']['label']) . '</a>'
            . '</div></section>' . "\n"
            . $sectionsHtml . "\n"
            . '</main>' . "\n"
            . '<footer><div class="wrap foot">'
            . '<div>&copy; ' . date('Y') . ' ' . self::h($brand['name']) . ' &middot; ' . self::h($brand['tagline']) . '</div>'
            . '<div class="foot-links">'
            . '<a href="/legal/privacy.html">Prywatność</a>'
            . '<a href="/legal/terms.html">Regulamin</a>'
            . '<a href="/legal/sla.html">SLA</a>'
            . '<a href="/legal/dpa.html">DPA</a>'
            . '<a href="/?op=config">DSL JSON</a>'
            . '<a href="/?op=openapi">OpenAPI</a>'
            . '<a href="https://user.oqlos.com/">Panel klienta</a>'
            . '<a href="' . self::h($brand['orgUrl']) . '" target="_blank" rel="noopener noreferrer">GitHub oqlos</a>'
            . '</div></div></footer>' . "\n"
            . '<script src="https://api.prototypowanie.pl/client/live-prices.js" data-channel="pay-oqlos-com" defer></script>' . "\n"
            . '</body>' . "\n"
            . '</html>' . "\n";
    }
}
