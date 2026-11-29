<?php
declare(strict_types=1);

final class JoiaCodeReply
{
    public const DAILY_LIMIT = 4;
    private const MAX_LINES = 3;

    private ?Closure $onProse;
    private string $pending = '';
    private string $prose = '';
    private int $proseBreaks = 0;
    private array $snippets = [];
    private bool $announcedSnippet = false;
    private ?string $fence = null;
    private string $language = '';
    private bool $quoted = false;
    private array $codeLines = [];
    private int $codeLineCount = 0;
    private int $rawBreaks = 0;

    public function __construct(?callable $onProse = null)
    {
        $this->onProse = $onProse === null ? null : Closure::fromCallable($onProse);
    }

    public function append(string $delta): void
    {
        $this->pending .= $delta;
        $offset = 0;
        // A CR at the end of a chunk may be split from its LF.
        while (preg_match('/\r\n|\r(?!\z)|\n|\xC2\x85|\xE2\x80[\xA8\xA9]/', $this->pending, $match, PREG_OFFSET_CAPTURE, $offset)) {
            [$newline, $position] = $match[0];
            $this->acceptLine(substr($this->pending, $offset, $position - $offset));
            $offset = $position + strlen($newline);
        }
        $this->pending = substr($this->pending, $offset);
    }

    public function finish(): void
    {
        if ($this->pending !== '') $this->acceptLine(rtrim($this->pending, "\r"));
        $this->pending = '';
        if ($this->fence === null) $this->finishCode();
    }

    public function published(): string
    {
        return $this->onProse === null ? '' : $this->prose;
    }

    public function hasVisibleContent(int $slots): bool
    {
        return $this->prose !== '' || ($slots > 0 && $this->snippets !== []);
    }

    public function needsSnippet(int $slots): bool
    {
        return $slots > 0 && $this->announcedSnippet && $this->snippets === [];
    }

    public function acceptReplacementSnippet(self $replacement): void
    {
        // The original advice may already be visible. Only the independently
        // validated example can be appended to that response.
        if ($this->snippets === [] && $replacement->snippets !== []) {
            $this->snippets[] = $replacement->snippets[0];
        }
    }

    public function compose(int $slots): array
    {
        $available = array_slice($this->snippets, 0, max(0, $slots));
        $parts = $this->prose === '' ? $available : [$this->prose, ...$available];
        return [implode("\n\n", $parts), count($available)];
    }

    private function acceptLine(string $line): void
    {
        if ($this->fence !== null) {
            if ($this->quoted) $line = preg_replace('/^\h*(?:>\h?)+/', '', $line) ?? $line;
            $closing = '/^\h*' . preg_quote($this->fence, '/') . preg_quote($this->fence[0], '/') . '*\h*$/D';
            if (preg_match($closing, $line)) {
                $this->finishCode();
                $this->fence = null;
            } else {
                $this->addCodeLine($line);
            }
            return;
        }

        // A fence may be wrapped in a blockquote or nested in a list.
        if (preg_match('/^\h*((?:>\h*|(?:[-*+]|\d{1,9}[.)])\h+)*)((?:`{3,}|~{3,}))[\t ]*([^\s`~]*)[^`~]*$/D', $line, $fence)) {
            $this->finishCode();
            $this->quoted = str_contains($fence[1], '>');
            $this->fence = $fence[2];
            $this->language = $fence[3];
            return;
        }

        if (trim($line) === '') {
            if ($this->codeLineCount > 0) $this->rawBreaks++;
            else if ($this->prose !== '') $this->proseBreaks++;
            return;
        }

        $body = preg_replace('/^\h*(?:>\h*|(?:[*+-]|\d{1,9}[.)])\h+)*/', '', $line) ?? $line;
        $indented = preg_match('/^(?: {4}|\t)/', $line) && trim($line) === $body
            && ($this->prose === '' || $this->proseBreaks > 1 || $this->codeLineCount > 0);
        $codeComment = $this->codeLineCount > 0 && $this->rawBreaks === 0
            && preg_match('/^(?:\/\/|\/\*|#(?!#)|--\h)/', $body);
        if ($indented || $codeComment || self::looksLikeCode($body)) {
            if ($this->rawBreaks > 0 && $this->codeLineCount <= self::MAX_LINES) {
                $remaining = self::MAX_LINES - count($this->codeLines);
                $this->codeLines = array_merge($this->codeLines, array_fill(0, min($this->rawBreaks, $remaining), ''));
                $this->codeLineCount += $this->rawBreaks;
            }
            $this->rawBreaks = 0;
            $this->addCodeLine($indented ? (preg_replace('/^(?: {4}|\t)/', '', $line) ?? $line) : $body);
            return;
        }

        $this->finishCode();
        $safe = $this->proseLine($line);
        if (trim($safe) === '') return;
        $delta = str_repeat("\n", $this->proseBreaks) . $safe;
        $this->prose .= $delta;
        $this->proseBreaks = 1;
        if ($this->onProse !== null) ($this->onProse)($delta);
    }

    private function addCodeLine(string $line): void
    {
        $this->codeLineCount++;
        if ($this->codeLineCount <= self::MAX_LINES) $this->codeLines[] = $line;
    }

    private function finishCode(): void
    {
        if ($this->codeLineCount <= self::MAX_LINES) $this->addSnippet(implode("\n", $this->codeLines), $this->language);
        $this->language = '';
        $this->codeLines = [];
        $this->codeLineCount = 0;
        $this->rawBreaks = 0;
    }

    private function addSnippet(string $code, string $language = ''): void
    {
        if (count($this->snippets) >= self::DAILY_LIMIT || trim($code) === '') return;
        $marker = '```';
        preg_match_all('/`+/', $code, $runs);
        foreach ($runs[0] as $run) {
            if (strlen($run) >= strlen($marker)) $marker = str_repeat('`', strlen($run) + 1);
        }
        $language = preg_replace('/[^\w.+#-]/', '', $language) ?? '';
        $this->snippets[] = $marker . $language . "\n" . $code . "\n" . $marker;
    }

    private function proseLine(string $line): string
    {
        $sentences = preg_split('/(?<=[.!?])\h+(?=[\p{Lu}])/u', $line) ?: [$line];
        $safe = [];
        foreach ($sentences as $sentence) {
            // Keep names such as `items-center` and `App.tsx` in the explanation.
            $inline = preg_match_all('/(?<!`)(`+)(?!`)(.*?)\1(?!`)/', $sentence, $spans, PREG_SET_ORDER);
            $hasCode = false;
            if ($inline) {
                foreach ($spans as $span) {
                    if (strlen($span[1]) < 3 && !self::looksLikeCode(trim($span[2]), true)) continue;
                    $this->addSnippet($span[2]);
                    $hasCode = true;
                }
            }
            if (!$hasCode && preg_match('/\b(?:rode|execute|digite|copie|use o comando)\h+(.+)$/iu', $sentence, $command)) {
                $candidate = preg_split('/\h+(?:e (?:veja|compare|confira|verifique)|para (?:ver|conferir|testar|verificar))\b/iu', $command[1], 2)[0];
                $candidate = preg_replace('/(?<=\w)[.!?]$/', '', $candidate) ?? $candidate;
                if (self::looksLikeCommand($candidate)) {
                    $this->addSnippet($candidate);
                    $hasCode = true;
                }
            }
            $text = preg_replace('/^[\s>\x60*#_+-]*(?:\d{1,9}[.)]\h+)?[*\x60]*|[*\x60]/u', '', $sentence) ?? $sentence;
            if (self::announcesSnippet($text)) {
                $this->announcedSnippet = true;
                continue;
            }
            if ($hasCode || self::isCodeNotice($text) || ($this->announcedSnippet && self::refersToSnippet($text))) continue;
            $safe[] = $sentence;
        }
        return count($safe) === count($sentences) ? $line : implode(' ', $safe);
    }

    private static function looksLikeCode(string $text, bool $inline = false): bool
    {
        if (self::looksLikeCommand($text)) return true;
        if (preg_match('/^(?:(?:const|let|var|export|import|from|def|function|class|using|package|namespace|return|echo)\h+\S'
            . '|(?:if|else|for|while|try|catch)\h*[({:]'
            . '|(?:SELECT\b.+\bFROM|INSERT\h+INTO|UPDATE\b.+\bSET|DELETE\h+FROM|(?:CREATE|ALTER|DROP)\h+TABLE)\b|SELECT\h+[^\r\n]+;\h*$'
            . '|<\/?[\p{L}][\w.:_-]*[\h>\/]|[{}\[\]()]+[);,{}\[\]]*$'
            . '|\$?[\w.]+(?:\[\S*\])?\h*(?:[+*\/:-]?=|=>|<-)\h*\S'
            . '|["\x27]?[\w$]+["\x27]?\h*:\h*(?:["\x27{}\[\]]|[+-]?\d|true\b|false\b|null\b)[^\r\n]*[,;]\h*$)/iu', $text)) return true;
        $arguments = $inline ? '\S.*' : '.*';
        return preg_match('/^[\w.\x24:]+\(' . $arguments . '\)\h*;?\h*(?:(?:\/\/|#).*)?$/Du', $text) === 1;
    }

    private static function looksLikeCommand(string $text): bool
    {
        return preg_match('/^(?:\$\h+)?(?:[\w.\/-]+\h+--[\w-]+|npx\h+[@\w.-]+|php\h+artisan\b|'
            . '(?:npm|yarn|pnpm|bun|pip3?|git|docker|kubectl|cd|mkdir|chmod|curl|node|python3?|dotnet|cargo|composer|go|flutter)\h+'
            . '(?:-[\w-]+|install|add|run|init|start|build|create|exec|status|clone|commit|push|pull|test|version|compose|require|'
            . '\.{1,2}(?:\/|$)|[\w.-]+\.[\w]+|["\x27\/]))/i', $text) === 1;
    }

    private static function announcesSnippet(string $text): bool
    {
        $snippet = '(?:trecho|comando|c[óo]digo|implementa[çc][ãa]o|exemplo(?:\h+\p{L}+){0,2}\h+(?:de\h+c[óo]digo|'
            . 'em\h+(?!(?:palavras|prosa|texto|linguagem\h+natural|que|um|uma|passos)\b)[\w+#.-]+))';
        return preg_match('/^(?:(?:claro|certo|perfeito)[!,]\h*)?(?:(?:segue|aqui (?:est[áa]|vai|tem)|abaixo (?:est[áa]|vai)|'
            . '(?:veja|confira)(?:\h+a\h+seguir)?|(?:vou|posso) (?:mostrar|dar|fornecer|escrever))'
            . '\h+(?:um[ao]?\h+|o\h+|a\h+)?(?:(?:breve|pequeno|curto)\h+)?' . $snippet
            . '(?=\W|\z)(?!\h+que\h+voc[êe]\h+(?:enviou|escreveu|mostrou))'
            . '|(?:o\h+)?(?:c[óo]digo|comando)\h+(?:correto\h+[ée]\b|[ée]\h*(?:[:：]|o\h+seguinte\b)'
            . '|a\h+seguir\b|para\h+.{1,60}\h+[ée]\h*:)'
            . '|' . $snippet . '(?:\h+(?:abaixo|a\h+seguir))?\h*[:：]\h*$)/iu', $text) === 1;
    }

    private static function refersToSnippet(string $text): bool
    {
        return preg_match('/^(?:(?:nesse|neste|no)\h+(?:exemplo|trecho|bloco|comando|c[óo]digo)'
            . '|(?:o\h+que\h+)?(?:este|esse|o)\h+(?:trecho|comando|c[óo]digo)\h+(?:faz|mostra))\b/iu', $text) === 1;
    }

    private static function isCodeNotice(string $text): bool
    {
        return preg_match('/^(?:veja\h+como\h+(?:isso\h+)?(?:pode\h+ser\h+feito|fica)\h*[:：.]?\h*$'
            . '|(?:n[ãa]o\h+(?:posso|vou|consigo|poderei)\b.{0,58}|voc[êe]\h+(?:atingiu|esgotou)\b.{0,18})'
            . '(?:c[óo]digo|trechos?|limite|cota)'
            . '|(?:(?:a|o|sua|seu)\h+)?(?:cota|limite)(?:\h+di[áa]ri[ao]|\h+de\h+(?:c[óo]digos?|trechos?|exemplos?))\b)/iu', $text) === 1;
    }
}
