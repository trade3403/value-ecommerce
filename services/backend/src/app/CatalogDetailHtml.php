<?php
declare(strict_types=1);

namespace app;

use InvalidArgumentException;

/** Whitelist sanitizer for product detail HTML. Stores image object keys, never binary or external URLs. */
final class CatalogDetailHtml
{
    private const MAX_BYTES = 20000;
    private const TAGS = ['p'=>true,'br'=>true,'h2'=>true,'h3'=>true,'strong'=>true,'em'=>true,'u'=>true,'span'=>true,'ul'=>true,'ol'=>true,'li'=>true,'img'=>true];
    private const DROP = ['script'=>true,'style'=>true,'iframe'=>true,'object'=>true,'embed'=>true,'link'=>true,'meta'=>true,'form'=>true,'input'=>true,'textarea'=>true,'button'=>true,'svg'=>true,'math'=>true,'noscript'=>true];
    private const VOID = ['br'=>true,'img'=>true];

    public static function sanitize(mixed $value): ?string
    {
        if ($value === null) return null;
        if (!is_string($value)) throw new InvalidArgumentException('detail_html');
        if (strlen($value) > self::MAX_BYTES) throw new InvalidArgumentException('detail_html');
        if ($value === '') return '';
        if (!mb_check_encoding($value, 'UTF-8')) throw new InvalidArgumentException('detail_html');
        $html = self::emit(self::parse($value));
        if (strlen($html) > self::MAX_BYTES) throw new InvalidArgumentException('detail_html');
        return $html;
    }

    /** @return list<array{object_key:string,alt_text:?string}> */
    public static function detailMedia(string $html): array
    {
        $out = [];
        $seen = [];
        if ($html === '' || preg_match_all('/<img data-object-key="(catalog-images\/[0-9a-f]{32}\.(?:jpg|png))" alt="([^"]*)">/', $html, $matches, PREG_SET_ORDER) < 1) {
            return [];
        }
        foreach ($matches as $hit) {
            $key = $hit[1];
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $alt = html_entity_decode($hit[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $out[] = ['object_key'=>$key, 'alt_text'=>$alt !== '' ? $alt : null];
            if (count($out) > 50) throw new InvalidArgumentException('detail_html');
        }
        return $out;
    }

    public static function fromDetailImages(array $rows): string
    {
        $html = '';
        foreach ($rows as $row) {
            $key = $row['object_key'] ?? '';
            if (!is_string($key) || preg_match('/\Acatalog-images\/[0-9a-f]{32}\.(?:jpg|png)\z/D', $key) !== 1) continue;
            $alt = isset($row['alt_text']) && is_string($row['alt_text']) ? $row['alt_text'] : '';
            if (preg_match('/[\p{C}<>]/u', $alt) === 1 || mb_strlen($alt, 'UTF-8') > 255) $alt = '';
            $html .= '<p><img data-object-key="'.$key.'" alt="'.htmlspecialchars($alt, ENT_QUOTES | ENT_HTML5, 'UTF-8').'"></p>';
        }
        return $html;
    }

    /** @param array<string,string> $mediaIds object_key => media id */
    public static function consumerHtml(?string $html, string $productId, array $mediaIds): ?string
    {
        if ($html === null || $html === '') return $html;
        $clean = self::sanitize($html);
        if ($clean === null || $clean === '') return $clean;
        return preg_replace_callback('/<img data-object-key="(catalog-images\/[0-9a-f]{32}\.(?:jpg|png))" alt="([^"]*)">/', static function (array $m) use ($productId, $mediaIds): string {
            $id = $mediaIds[$m[1]] ?? null;
            if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,19}\z/D', $id) !== 1) return '';
            return '<img src="/api/app/v1/products/'.$productId.'/media/'.$id.'" alt="'.$m[2].'">';
        }, $clean) ?? '';
    }

    /** @return list<array{type:string,text?:string,tag?:string,attrs?:array<string,string>,children?:list}> */
    private static function parse(string $html): array
    {
        $nodes = [];
        $stack = [];
        $len = strlen($html);
        $i = 0;
        $append = static function (array $node) use (&$nodes, &$stack): void {
            if ($stack === []) $nodes[] = $node;
            else $stack[count($stack) - 1]['children'][] = $node;
        };
        $push = static function (array $node) use (&$stack, $append): void {
            $node['children'] = [];
            $append($node);
            $stack[] = &$node;
            // The appended copy is separate; keep stack pointers into the tree.
        };
        // Rebuild with explicit tree references.
        $root = ['type'=>'root','children'=>[]];
        $stack = [&$root];
        while ($i < $len) {
            if ($html[$i] !== '<') {
                $next = strpos($html, '<', $i);
                $text = $next === false ? substr($html, $i) : substr($html, $i, $next - $i);
                $i = $next === false ? $len : $next;
                $stack[count($stack) - 1]['children'][] = ['type'=>'text','text'=>html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
                continue;
            }
            if (substr($html, $i, 4) === '<!--') {
                $end = strpos($html, '-->', $i + 4);
                $i = $end === false ? $len : $end + 3;
                continue;
            }
            if ($i + 1 < $len && ($html[$i + 1] === '!' || $html[$i + 1] === '?')) {
                $end = strpos($html, '>', $i + 2);
                $i = $end === false ? $len : $end + 1;
                continue;
            }
            $end = self::tagEnd($html, $i);
            if ($end === null) {
                $stack[count($stack) - 1]['children'][] = ['type'=>'text','text'=>'<'];
                $i++;
                continue;
            }
            $raw = substr($html, $i + 1, $end - $i - 1);
            $i = $end + 1;
            $closing = str_starts_with($raw, '/');
            if ($closing) $raw = substr($raw, 1);
            if (!preg_match('/\A\s*([A-Za-z][A-Za-z0-9]*)/', $raw, $nameHit)) continue;
            $tag = strtolower($nameHit[1]);
            if ($tag === 'b') $tag = 'strong';
            if ($tag === 'i') $tag = 'em';
            if ($tag === 'div') $tag = 'p';
            if ($tag === 'font') $tag = 'span';
            if ($closing) {
                for ($s = count($stack) - 1; $s > 0; $s--) {
                    if (($stack[$s]['tag'] ?? '') === $tag) {
                        $stack = array_slice($stack, 0, $s);
                        break;
                    }
                }
                continue;
            }
            if (isset(self::DROP[$tag])) {
                if (!str_ends_with(rtrim($raw), '/') && !isset(self::VOID[$tag])) $i = self::skipUntilClose($html, $i, $nameHit[1]);
                continue;
            }
            $attrs = self::attrs($raw);
            if (!isset(self::TAGS[$tag])) continue;
            $node = ['type'=>'element','tag'=>$tag,'attrs'=>[],'children'=>[]];
            if ($tag === 'img') {
                $key = $attrs['data-object-key'] ?? '';
                if (preg_match('/\Acatalog-images\/[0-9a-f]{32}\.(?:jpg|png)\z/D', $key) !== 1) continue;
                $alt = $attrs['alt'] ?? '';
                if (preg_match('/[\p{C}<>]/u', $alt) === 1 || mb_strlen($alt, 'UTF-8') > 255) $alt = '';
                $node['attrs'] = ['data-object-key'=>$key, 'alt'=>$alt];
                $stack[count($stack) - 1]['children'][] = $node;
                continue;
            }
            if ($tag === 'br') {
                $stack[count($stack) - 1]['children'][] = $node;
                continue;
            }
            $style = self::style($attrs['style'] ?? '', $attrs['color'] ?? '', $attrs['align'] ?? '');
            if ($style !== '') $node['attrs']['style'] = $style;
            $stack[count($stack) - 1]['children'][] = $node;
            if (!str_ends_with(rtrim($raw), '/')) {
                $stack[] = &$stack[count($stack) - 1]['children'][count($stack[count($stack) - 1]['children']) - 1];
            }
        }
        return $root['children'];
    }

    private static function emit(array $nodes): string
    {
        $html = '';
        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'text') {
                $html .= htmlspecialchars($node['text'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
                continue;
            }
            $tag = $node['tag'] ?? '';
            if ($tag === 'br') { $html .= '<br>'; continue; }
            if ($tag === 'img') {
                $html .= '<img data-object-key="'.$node['attrs']['data-object-key'].'" alt="'.htmlspecialchars($node['attrs']['alt'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8').'">';
                continue;
            }
            $style = $node['attrs']['style'] ?? '';
            $html .= '<'.$tag.($style !== '' ? ' style="'.$style.'"' : '').'>'.self::emit($node['children'] ?? []).'</'.$tag.'>';
        }
        return $html;
    }

    private static function tagEnd(string $html, int $start): ?int
    {
        $len = strlen($html);
        $quote = '';
        for ($i = $start + 1; $i < $len; $i++) {
            $ch = $html[$i];
            if ($quote !== '') {
                if ($ch === $quote) $quote = '';
                continue;
            }
            if ($ch === '"' || $ch === "'") { $quote = $ch; continue; }
            if ($ch === '>') return $i;
            if ($ch === '<') return null;
        }
        return null;
    }

    private static function skipUntilClose(string $html, int $i, string $tag): int
    {
        if (preg_match('/<\/'.preg_quote($tag, '/').'\s*>/i', $html, $m, PREG_OFFSET_CAPTURE, $i) === 1) {
            return $m[0][1] + strlen($m[0][0]);
        }
        return strlen($html);
    }

    /** @return array<string,string> */
    private static function attrs(string $raw): array
    {
        $out = [];
        if (preg_match_all('/([A-Za-z_:][A-Za-z0-9:._-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/', $raw, $hits, PREG_SET_ORDER) < 1) return $out;
        foreach ($hits as $hit) {
            $name = strtolower($hit[1]);
            // Empty quoted values such as alt="" leave later captures unset.
            // Prefer the delimiter actually used, and never pass null to decode.
            $value = '';
            if (preg_match('/=\s*"/', $hit[0]) === 1) $value = $hit[2] ?? '';
            elseif (preg_match("/=\s*'/", $hit[0]) === 1) $value = $hit[3] ?? '';
            else $value = $hit[4] ?? '';
            $out[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $out;
    }

    private static function style(string $style, string $color, string $align): string
    {
        $out = [];
        $pairs = $style === '' ? [] : explode(';', $style);
        if ($color !== '') $pairs[] = 'color:'.$color;
        if ($align !== '') $pairs[] = 'text-align:'.$align;
        foreach ($pairs as $part) {
            $bits = explode(':', $part, 2);
            if (count($bits) !== 2) continue;
            $name = strtolower(trim($bits[0]));
            $value = strtolower(trim($bits[1]));
            if ($name === 'text-align' && in_array($value, ['left','center','right'], true)) $out['text-align'] = 'text-align:'.$value;
            if ($name === 'color') {
                $hex = self::color($value);
                if ($hex !== null) $out['color'] = 'color:'.$hex;
            }
        }
        return implode(';', $out);
    }

    private static function color(string $value): ?string
    {
        if (preg_match('/\A#([0-9a-f]{3}|[0-9a-f]{6})\z/', $value) === 1) return $value;
        if (preg_match('/\Argb\(\s*([0-9]{1,3})\s*,\s*([0-9]{1,3})\s*,\s*([0-9]{1,3})\s*\)\z/', $value, $m) === 1) {
            foreach ([1,2,3] as $n) if ((int)$m[$n] > 255) return null;
            return sprintf('#%02x%02x%02x', (int)$m[1], (int)$m[2], (int)$m[3]);
        }
        return null;
    }
}
