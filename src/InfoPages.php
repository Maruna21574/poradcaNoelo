<?php
declare(strict_types=1);

/**
 * Informácie o obchode (obchodné podmienky, platba a doručenie, reklamácie, odstúpenie od zmluvy, ochrana údajov).
 *
 * Texty sa raz za týždeň stiahnu z verejných stránok noelo.sk, rozdelia na menšie časti a uložia do databázy.
 * Poradca pri otázke zákazníka vyhľadá najvhodnejšie časti (nástroj info_obchod) a odpovedá len z nich.
 * Stránky sa dajú zmeniť v config.php ('info_pages').
 */
final class InfoPages
{
    /** Predvolené stránky: url => názov */
    public const DEFAULT_PAGES = [
        'https://www.noelo.sk/stranka/obchodne-podmienky' => 'Obchodné podmienky',
        'https://www.noelo.sk/stranka/platba-a-dorucenie' => 'Platba a doručenie',
        'https://www.noelo.sk/stranka/reklamacny-poriadok' => 'Reklamačný poriadok',
        'https://www.noelo.sk/stranka/formulare-na-stiahnutie' => 'Vrátenie tovaru, výmena, reklamácia (formuláre)',
        'https://www.noelo.sk/stranka/odstupenie-od-zmluvy' => 'Odstúpenie od zmluvy',
        'https://www.noelo.sk/stranka/ochrana-osobnych-udajov' => 'Ochrana osobných údajov',
    ];

    private const CHUNK = 900;     // cieľová dĺžka jednej časti (znaky)
    private const STOP = ['a','aj','ako','ale','alebo','do','na','pre','s','so','z','zo','od','v','vo','k','ku','o','po','pri','za','je','su','sa','si','to','ten','ta','co','ci','mam','chcem','moze','mozem','kolko','kedy','kde','nie','ano'];

    /** Na testy: funkcia(url) => html|null */
    public static $fetch = null;

    public static function pages(): array
    {
        $cfg = config('info_pages');
        return is_array($cfg) && $cfg ? $cfg : self::DEFAULT_PAGES;
    }

    /** Je čas obnoviť texty? (raz za 7 dní, alebo ak ešte nie sú) */
    public static function due(): bool
    {
        $last = Settings::get('info_updated');
        return $last === '' || strtotime($last) < time() - 7 * 86400;
    }

    public static function count(): int
    {
        return (int)db()->query('SELECT COUNT(*) FROM info_chunks')->fetchColumn();
    }

    /** Stiahne stránky a uloží ich. @return array{pages:int,chunks:int} */
    public static function refresh(?callable $log = null): array
    {
        $pdo = db();
        $pages = 0; $chunks = 0;
        foreach (self::pages() as $url => $title) {
            $html = self::get($url);
            if ($html === null) { if ($log) $log("  Nepodarilo sa stiahnuť: $url"); continue; }
            $text = self::extractText($html);
            if (mb_strlen($text) < 120) { if ($log) $log("  Stránka je prázdna alebo bez textu: $title"); continue; }
            $parts = self::split($text);
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM info_chunks WHERE url = ?')->execute([$url]);
            $ins = $pdo->prepare('INSERT INTO info_chunks(url, title, pos, text, search_text, updated_at) VALUES(?,?,?,?,?,?)');
            foreach ($parts as $i => $p) $ins->execute([$url, $title, $i, $p, normalize_text($title . ' ' . $p), now()]);
            $pdo->commit();
            $pages++; $chunks += count($parts);
            if ($log) $log("  $title: " . count($parts) . ' častí');
        }
        if ($pages > 0) Settings::set('info_updated', now());
        return ['pages' => $pages, 'chunks' => $chunks];
    }

    private static function get(string $url): ?string
    {
        if (is_callable(self::$fetch)) return (self::$fetch)($url);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (DarcekovyPoradca/' . PORADCA_VERSION . '; +noelo.sk)',
        ]);
        $html = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        return is_string($html) && $code === 200 ? $html : null;
    }

    /** Hlavný text stránky (blok #pD na noelo.sk). Odkazy na súbory sa zapíšu ako „názov (adresa)“. */
    public static function extractText(string $html): string
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        $x = new DOMXPath($doc);
        $root = $x->query('//div[@id="pD"]')->item(0);
        if (!$root) return '';
        foreach ($x->query('.//script|.//style|.//form', $root) as $n) $n->parentNode->removeChild($n);
        foreach ($x->query('.//a[@href]', $root) as $a) {
            /** @var DOMElement $a */
            $href = $a->getAttribute('href');
            if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, 'mailto:') || str_starts_with($href, 'tel:')) continue;
            if (!preg_match('~^https?://~', $href)) $href = rtrim(Crawler::BASE, '/') . '/' . ltrim(preg_replace('~^(\.\./)+~', '', $href), '/');
            $a->appendChild($doc->createTextNode(' (' . $href . ')'));
        }
        // zalomenia riadkov pri blokových prvkoch
        foreach ($x->query('.//p|.//br|.//li|.//h1|.//h2|.//h3|.//h4|.//tr|.//div', $root) as $n) {
            $n->appendChild($doc->createTextNode("\n"));
        }
        $t = html_entity_decode($root->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = str_replace("\xC2\xA0", ' ', $t);
        $t = preg_replace('/[ \t]+/u', ' ', $t) ?? $t;
        $t = preg_replace('/\s*\n\s*/u', "\n", $t) ?? $t;
        return trim($t);
    }

    /** Rozdelí text na časti po odsekoch (cca CHUNK znakov). */
    public static function split(string $text): array
    {
        $out = []; $cur = '';
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if ($cur !== '' && mb_strlen($cur) + mb_strlen($line) > self::CHUNK) { $out[] = $cur; $cur = ''; }
            // veľmi dlhý odsek rozdelíme po vetách
            while (mb_strlen($line) > self::CHUNK * 1.5) {
                $cut = mb_strrpos(mb_substr($line, 0, self::CHUNK), '. ');
                $cut = $cut === false ? self::CHUNK : $cut + 1;
                if ($cur !== '') { $out[] = $cur; $cur = ''; }
                $out[] = trim(mb_substr($line, 0, $cut));
                $line = trim(mb_substr($line, $cut));
            }
            $cur .= ($cur === '' ? '' : "\n") . $line;
        }
        if ($cur !== '') $out[] = $cur;
        return $out;
    }

    /**
     * Vyhľadá najvhodnejšie časti pre otázku.
     * @return array<int,array{title:string,url:string,text:string}>
     */
    public static function search(string $query, int $limit = 4): array
    {
        $stems = [];
        foreach (explode(' ', normalize_text($query)) as $t) {
            if ($t === '' || in_array($t, self::STOP, true) || ctype_digit($t)) continue;
            $len = strlen($t);
            $stems[] = $len >= 6 ? substr($t, 0, $len - 2) : ($len === 5 ? substr($t, 0, 4) : $t);
        }
        $stems = array_values(array_unique($stems));
        $rows = db()->query('SELECT url, title, pos, text, search_text FROM info_chunks')->fetchAll();
        $scored = [];
        foreach ($rows as $r) {
            $words = explode(' ', $r['search_text']);
            $score = 0;
            foreach ($stems as $s) {
                $hits = 0;
                foreach ($words as $w) if ($w !== '' && str_starts_with($w, $s)) { $hits++; if ($hits >= 3) break; }
                if ($hits) $score += 1 + 0.4 * ($hits - 1);
            }
            if ($score > 0) $scored[] = [$score, $r];
        }
        usort($scored, fn($a, $b) => [$b[0], $a[1]['pos']] <=> [$a[0], $b[1]['pos']]);
        $out = [];
        foreach (array_slice($scored, 0, $limit) as [, $r]) $out[] = ['title' => $r['title'], 'url' => $r['url'], 'text' => $r['text']];
        return $out;
    }

    /** Text pre AI: nájdené časti aj so zdrojom. */
    public static function forAi(array $hits): string
    {
        $out = [];
        foreach ($hits as $h) $out[] = "[{$h['title']} – {$h['url']}]\n{$h['text']}";
        return implode("\n\n", $out);
    }
}
