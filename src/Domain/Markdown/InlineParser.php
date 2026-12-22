<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Markdown;

use Fluko\DocImport\Domain\Document\Findings;
use Fluko\DocImport\Domain\Document\Html;
use Fluko\DocImport\Domain\Document\Image;
use Fluko\DocImport\Domain\Document\LossKind;
use Fluko\DocImport\Domain\Document\Marker;
use Fluko\DocImport\Domain\Docx\Package;

defined('ABSPATH') || exit;

/** Formatting, links, pictures and notes inside one piece of text. */
final class InlineParser
{
    /** Never in a text: Source drops the characters below a space. */
    private const HOLD = "\x1A";
    private const LINK = '\[((?:[^\[\]\\\\]|\\\\.|\[(?:[^\[\]\\\\]|\\\\.)*\])*)\]';
    private const TARGET = '\(\s*(?:<([^>]*)>|((?:[^\s()\\\\]|\\\\.|\((?:[^\s()\\\\]|\\\\.)*\))*))(?:\s+(?:"[^"]*"|\'[^\']*\'))?\s*\)';

    private string $file = '';
    /** @var array<string, string> */
    private array $links = [];
    private int $lists = 0;
    /** @var array<array-key, int> */
    private array $names = [];
    /** Places without text of their own, for the next block. */
    private string $kept = '';
    /** @var list<string> */
    private array $held = [];
    /** @var list<string> The same places as they were in the text. */
    private array $raw = [];

    /**
     * @param list<string> $files Files with text, links between them stay links.
     */
    public function __construct(
        private readonly Package $package,
        private readonly Findings $findings,
        private readonly array $files,
    ) {}

    /**
     * @param array<string, string> $links Addresses by the name of a reference.
     */
    public function enter(string $file, array $links): void
    {
        $this->links = $links;

        if ($this->file !== $file) {
            $this->file = $file;
            $this->names = [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return ['file' => $this->file, 'names' => $this->names, 'kept' => $this->kept, 'lists' => $this->lists];
    }

    /**
     * @param array<array-key, mixed> $state
     */
    public function restore(array $state): void
    {
        $this->file = is_string($state['file'] ?? null) ? $state['file'] : '';
        $this->kept = is_string($state['kept'] ?? null) ? $state['kept'] : '';
        $this->lists = is_int($state['lists'] ?? null) ? $state['lists'] : 0;

        foreach (is_array($state['names'] ?? null) ? $state['names'] : [] as $name => $times) {
            $this->names[(string) $name] = is_int($times) ? $times : 0;
        }
    }

    /** Name of the next list. */
    public function list(): string
    {
        return 'md' . ++$this->lists;
    }

    public function keep(string $bookmarks): void
    {
        $this->kept .= $bookmarks;
    }

    /** Mark of a heading, by the name in the file and by the one GitHub gives. */
    public function place(string $text, string $name): string
    {
        $slug = str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{N}\p{M} _-]/u', '', mb_strtolower($text)));
        $times = $this->names[$slug] = ($this->names[$slug] ?? -1) + 1;
        $marks = $this->findings->bookmark($this->file . '#' . $slug . ($times > 0 ? '-' . $times : ''));

        return $name === '' ? $marks : $marks . $this->findings->bookmark($this->file . '#' . $name);
    }

    /** A picture that is alone in its paragraph. */
    public function image(string $text): ?Image
    {
        if (preg_match('/^!' . self::LINK . '(?:' . self::TARGET . '|\[([^\]]*)\])(?:\{[^}]*\})?$/s', $text, $match) !== 1) {
            return null;
        }

        return $this->picture($match[1], $this->address($match));
    }

    public function html(string $text): string
    {
        $before = [$this->held, $this->raw];
        $this->held = $this->raw = [];
        $html = trim($this->parse($text));
        $html = $this->release($html);
        [$this->held, $this->raw] = $before;

        if ($this->kept !== '' && Marker::isVisible($html)) {
            $html = $this->kept . $html;
            $this->kept = '';
        }

        return $html;
    }

    private function parse(string $text): string
    {
        $text = Marker::clean($text);
        $rules = [
            // Code first: nothing inside it means anything.
            '/(?<!`)(`+)(?!`)(.+?)(?<!`)\1(?!`)/s' => fn(array $match): string => '<code>' . Html::text((string) preg_replace('/^ (.*) $/s', '$1', strtr($match[2], "\n", ' '))) . '</code>',
            '/\\\\([!-\/:-@\[-`{-~])/' => static fn(array $match): string => Html::text($match[1]),
            '/(?<!\$)\$\$(.+?)\$\$/s' => fn(array $match): string => $this->findings->lose(LossKind::Formula, $match[1]),
            '/<!--.*?-->/s' => static fn(): string => '',
            '/<img\s[^>]*>/i' => fn(array $match): ?string => $this->inlinePicture(self::attribute($match[0], 'alt'), self::attribute($match[0], 'src')),
            '/!' . self::LINK . '(?:' . self::TARGET . '|\[([^\]]*)\])(?:\{[^}]*\})?/s' => fn(array $match): ?string => $this->inlinePicture($match[1], $this->address($match)),
            '/\[\^([^\]\s]+)\]/' => fn(array $match): string => $this->findings->note($this->file . ':' . $match[1]),
            '/' . self::LINK . '(?:' . self::TARGET . '|\[([^\]]*)\])(?:\{[^}]*\})?/s' => fn(array $match): ?string => $this->reference($match),
            '/\[([^\[\]]+)\]/' => fn(array $match): ?string => $this->named($match[1]) === null ? null : $this->link($match[1], (string) $this->named($match[1])),
            '/<((?:https?|mailto|tel|ftp):[^\s<>]+)>/i' => fn(array $match): string => $this->link('', $match[1]),
            '/<a\s[^>]*href[^>]*>(.*?)<\/a>/is' => fn(array $match): string => $this->link($match[1], self::attribute($match[0], 'href')),
            '/<(?:a|span|div)\s[^>]*(?:id|name)\s*=[^>]*>/i' => fn(array $match): string => $this->findings->bookmark($this->file . '#' . (self::attribute($match[0], 'id') ?: self::attribute($match[0], 'name'))),
            '/<br\s*\/?>/i' => static fn(): string => '<br>',
            '/<(\/?)(sub|sup|strong|em|s|code|b|i|del)>/i' => static fn(array $match): string => '<' . $match[1] . strtr(strtolower($match[2]), ['del' => 's', 'strong' => 'strong', 'sub' => 'sub', 'sup' => 'sup', 'em' => 'em', 'code' => 'code', 'b' => 'strong', 'i' => 'em', 's' => 's']) . '>',
            // Other tags go, the text between them stays.
            '/<\/?[a-z][a-z0-9-]*(?:\s[^<>]*)?\/?>/i' => static fn(): string => '',
            '/&(?:#\d{1,7}|#x[0-9a-f]{1,6}|[a-z][a-z0-9]{1,31});/i' => static fn(array $match): string => Html::text(Marker::clean(html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'))),
            '~(?<![\w/])https?://[^\s<>\x1A]*[^\s<>\x1A.,:;!?"\'*_)\]]~i' => fn(array $match): string => $this->link('', $match[0]),
        ];

        foreach ($rules as $pattern => $replace) {
            $text = Marker::rewrite($pattern, function (array $match) use ($replace): string {
                $html = $replace($match);

                return $html === null ? $match[0] : $this->hold($html, $match[0]);
            }, $text);
        }

        $text = Html::text((string) preg_replace('/(?: {2,}|\\\\)\n/', $this->hold('<br>', "\n"), $text));

        return strtr($this->emphasis($text), "\n", ' ');
    }

    private function emphasis(string $text): string
    {
        $rules = [
            '/\*\*\*(?=\S)(.+?)(?<=\S)\*\*\*/s' => ['<strong><em>', '</em></strong>'],
            '/\*\*(?=\S)(.+?)(?<=\S)\*\*(?!\*)/s' => ['<strong>', '</strong>'],
            '/(?<![\p{L}\p{N}_])__(?=\S)(.+?)(?<=\S)__(?![\p{L}\p{N}_])/su' => ['<strong>', '</strong>'],
            '/(?<!\*)\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?!\*)/s' => ['<em>', '</em>'],
            '/(?<![\p{L}\p{N}_])_(?=[^\s_])(.+?)(?<=[^\s_])_(?![\p{L}\p{N}_])/su' => ['<em>', '</em>'],
            '/~~(?=\S)(.+?)(?<=\S)~~/s' => ['<s>', '</s>'],
        ];

        foreach ($rules as $pattern => [$open, $close]) {
            // Signs that cross another pair would give broken markup.
            $text = Marker::rewrite($pattern, static fn(array $match): string => self::isWhole($match[1]) ? $open . $match[1] . $close : $match[0], $text);
        }

        return $text;
    }

    private static function isWhole(string $html): bool
    {
        $open = [];

        foreach (preg_match_all('~<(/?)(\w+)>~', $html, $tags, PREG_SET_ORDER) > 0 ? $tags : [] as [, $slash, $name]) {
            if ($slash === '') {
                $open[] = $name;
            } elseif (array_pop($open) !== $name) {
                return false;
            }
        }

        return $open === [];
    }

    /**
     * @param array<array-key, string> $match
     */
    private function reference(array $match): ?string
    {
        $address = $this->address($match);

        return $address === null ? null : $this->link($match[1], $address);
    }

    /**
     * Address of a link: right after the text or by the name of a reference.
     *
     * @param array<array-key, string> $match
     */
    private function address(array $match): ?string
    {
        if (! isset($match[4])) {
            return self::unescape($match[2] !== '' ? $match[2] : $match[3] ?? '');
        }

        return $this->named($match[4] !== '' ? $match[4] : $match[1]);
    }

    private function link(string $text, string $address): string
    {
        $html = $text === '' ? Html::text((string) preg_replace('/^(?:mailto|tel):/i', '', $address)) : $this->parse($text);
        $visible = $this->release($html);

        // A page cannot hold a link inside a link.
        if ($address === '' || str_contains($visible, '<a ') || ! Marker::isVisible($visible)) {
            return $html;
        }

        [$path, $name] = explode('#', $address, 2) + ['', ''];
        $file = $path === '' ? $this->file : $this->resolve($path);

        if (in_array($file, $this->files, true)) {
            $place = $name === '' ? $file : $file . '#' . rawurldecode($name);

            return '<a href="' . $this->findings->link($place, $visible) . '">' . $html . '</a>';
        }

        if (! Html::isPublic($address)) {
            $this->findings->lose(LossKind::LocalLink, Marker::plain($visible) . ' (' . $address . ')');

            return $html;
        }

        return '<a href="' . Html::attribute($address) . '">' . $html . '</a>';
    }

    private function inlinePicture(string $alt, ?string $address): ?string
    {
        if ($address === null) {
            return null;
        }

        $image = $this->picture($alt, $address);

        return $image === null
            ? $this->findings->lose(preg_match('~^(?:https?:)?//~i', $address) === 1 ? LossKind::ExternalImage : LossKind::ImageFormat, $alt === '' ? $address : $alt)
            : $this->findings->inlineImage($image);
    }

    private function picture(string $alt, ?string $address): ?Image
    {
        $part = $address === null ? '' : $this->resolve($address);
        $type = $part !== '' && $this->package->has($part) ? $this->package->pictureType($part) : null;

        return $type === null ? null : new Image($part, $type, trim(Marker::plain($this->release($this->parse($alt)))));
    }

    /** Name inside the archive of an address written in the current file. */
    private function resolve(string $address): string
    {
        $address = rawurldecode((string) preg_replace('/[?#].*$/', '', $address));

        if (preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $address) === 1) {
            return '';
        }

        $path = [];

        foreach (explode('/', str_starts_with($address, '/') ? $address : dirname($this->file) . '/' . $address) as $step) {
            if ($step === '..') {
                array_pop($path);
            } elseif ($step !== '' && $step !== '.') {
                $path[] = $step;
            }
        }

        return implode('/', $path);
    }

    /** Finished markup waits aside, so the next rules do not touch it. */
    private function hold(string $html, string $raw): string
    {
        $this->held[] = $html;
        $this->raw[] = $raw;

        return self::HOLD . (count($this->held) - 1) . self::HOLD;
    }

    private function release(string $html): string
    {
        return self::fill($html, $this->held);
    }

    /**
     * @param list<string> $values
     */
    private static function fill(string $text, array $values): string
    {
        // What was held may hold something itself.
        while (str_contains($text, self::HOLD)) {
            $text = Marker::rewrite('/' . self::HOLD . '(\d+)' . self::HOLD . '/', static fn(array $match): string => $values[(int) $match[1]] ?? '', $text);
        }

        return $text;
    }

    /** Address by the name of a reference, the way the name is written in the file. */
    private function named(string $name): ?string
    {
        return $this->links[mb_strtolower(self::fill($name, $this->raw))] ?? null;
    }

    private static function attribute(string $tag, string $name): string
    {
        return preg_match('/\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $match) === 1
            ? html_entity_decode(implode('', array_slice($match, 1)), ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : '';
    }

    private static function unescape(string $text): string
    {
        return (string) preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $text);
    }
}
