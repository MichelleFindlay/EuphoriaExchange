<?php
declare(strict_types=1);

/*
 * A small, safe Markdown renderer for text the site shows but didn't write itself, such as
 * release notes from GitHub on the Updates tab. Everything is escaped first, so raw HTML
 * in the text is shown as text, never run. Supported: headings, paragraphs, bulleted and
 * numbered lists (nested by indenting), quotes, code blocks, horizontal rules, **bold**,
 * *italics*, `code` and [links](https://...) to http(s) addresses only.
 */

/** Renders Markdown as HTML (already escaped). Headings start at $topLevel (h3 by default). */
function render_markdown(string $markdown, int $topLevel = 3): string
{
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown));
    $html = '';
    $paragraph = [];
    $listStack = []; // [['type' => 'ul'|'ol', 'indent' => n], ...]
    $inCode = false;
    $code = [];

    $flushParagraph = static function () use (&$paragraph, &$html): void {
        if ($paragraph) {
            $html .= '<p>' . markdown_inline(implode(' ', array_map('trim', $paragraph))) . '</p>';
            $paragraph = [];
        }
    };
    $closeLists = static function (int $toDepth = 0) use (&$listStack, &$html): void {
        while (count($listStack) > $toDepth) {
            $html .= '</li></' . array_pop($listStack)['type'] . '>';
        }
    };

    foreach ($lines as $line) {
        if ($inCode) {
            if (preg_match('/^\s*```/', $line)) {
                $html .= '<pre><code>' . e(implode("\n", $code)) . '</code></pre>';
                $inCode = false;
                $code = [];
            } else {
                $code[] = $line;
            }
            continue;
        }
        if (preg_match('/^\s*```/', $line)) {
            $flushParagraph();
            $closeLists();
            $inCode = true;
            continue;
        }
        if (trim($line) === '') {
            $flushParagraph();
            continue; // a blank line inside a list keeps the list going
        }
        if (preg_match('/^(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $m)) {
            $flushParagraph();
            $closeLists();
            $level = min(6, $topLevel + max(0, strlen($m[1]) - 2)); // # and ## both use the top level
            $html .= "<h{$level}>" . markdown_inline($m[2]) . "</h{$level}>";
            continue;
        }
        if (preg_match('/^\s*([-*_])(\s*\1){2,}\s*$/', $line)) {
            $flushParagraph();
            $closeLists();
            $html .= '<hr>';
            continue;
        }
        if (preg_match('/^(\s*)([-*+]|\d{1,9}[.)])\s+(.*)$/', $line, $m)) {
            $flushParagraph();
            $indent = strlen(str_replace("\t", '    ', $m[1]));
            $type = ctype_digit(rtrim($m[2], '.)')) ? 'ol' : 'ul';
            // Close deeper lists we've come back out of.
            while ($listStack && $indent < end($listStack)['indent']) {
                $html .= '</li></' . array_pop($listStack)['type'] . '>';
            }
            if (!$listStack || $indent > end($listStack)['indent']) {
                $html .= "<{$type}><li>";
                $listStack[] = ['type' => $type, 'indent' => $indent];
            } elseif (end($listStack)['type'] !== $type) {
                $html .= '</li></' . array_pop($listStack)['type'] . "><{$type}><li>";
                $listStack[] = ['type' => $type, 'indent' => $indent];
            } else {
                $html .= '</li><li>';
            }
            $html .= markdown_inline($m[3]);
            continue;
        }
        if ($listStack && preg_match('/^\s+\S/', $line)) {
            $html .= ' ' . markdown_inline(trim($line)); // a wrapped list item
            continue;
        }
        if (preg_match('/^\s*>\s?(.*)$/', $line, $m)) {
            $flushParagraph();
            $closeLists();
            $html .= '<blockquote><p>' . markdown_inline($m[1]) . '</p></blockquote>';
            continue;
        }
        $closeLists();
        $paragraph[] = $line;
    }
    if ($inCode) {
        $html .= '<pre><code>' . e(implode("\n", $code)) . '</code></pre>';
    }
    $flushParagraph();
    $closeLists();
    return $html;
}

/** Inline Markdown: escapes the text, then adds `code`, **bold**, *italics* and safe links. */
function markdown_inline(string $text): string
{
    // Code spans first, kept aside so nothing inside them is formatted.
    $codes = [];
    $text = (string) preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$codes): string {
        $codes[] = '<code>' . e($m[1]) . '</code>';
        return "\x00" . (count($codes) - 1) . "\x00";
    }, $text);
    $text = e($text);
    // [text](https://...) links: only http and https, opening in a new tab.
    $text = (string) preg_replace_callback('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/i', static function (array $m): string {
        return '<a href="' . $m[2] . '" target="_blank" rel="noopener noreferrer">' . $m[1] . '</a>';
    }, $text);
    $text = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/', '<strong>$1</strong>', $text);
    $text = (string) preg_replace('/__(?=\S)(.+?)(?<=\S)__/', '<strong>$1</strong>', $text);
    $text = (string) preg_replace('/(?<![*\w])\*(?=\S)(.+?)(?<=\S)\*(?![*\w])/', '<em>$1</em>', $text);
    $text = (string) preg_replace('/(?<![_\w])_(?=\S)(.+?)(?<=\S)_(?![_\w])/', '<em>$1</em>', $text);
    // Single quotes: PCRE reads \x00 itself. A literal null byte in a pattern fails before PHP 8.2.
    return (string) preg_replace_callback('/\x00(\d+)\x00/', static fn (array $m): string => $codes[(int) $m[1]] ?? '', $text);
}
