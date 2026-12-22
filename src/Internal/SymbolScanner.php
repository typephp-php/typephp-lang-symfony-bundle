<?php

declare(strict_types=1);

namespace TypePHP\Symfony\Internal;

use PhpToken;

/**
 * Pure `\PhpToken` scanner extracting declared named classlike FQCNs from `.tphp` / `.php` source
 * without requiring `typephp/lang` at runtime.
 *
 * @internal
 */
final class SymbolScanner
{
    private const CLASSLIKE_TOKENS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
    ];

    private const DISALLOWED_PREV_TOKENS = [
        \T_DOUBLE_COLON => true,
        \T_OBJECT_OPERATOR => true,
        \T_NULLSAFE_OBJECT_OPERATOR => true,
        \T_FUNCTION => true,
        \T_CONST => true,
        \T_NEW => true,
    ];

    /**
     * @return list<string>
     */
    public static function extractDeclaredSymbols(string $source): array
    {
        if ($source === '') {
            return [];
        }

        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($source);
        $count = \count($tokens);
        $namespace = '';
        /** @var list<string> $symbols */
        $symbols = [];

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];

            if ($tok->id === \T_NAMESPACE) {
                $prev = self::previousSignificant($tokens, $i);
                if ($prev !== null && isset(self::DISALLOWED_PREV_TOKENS[$prev->id])) {
                    continue;
                }

                $next = self::nextSignificantWithIndex($tokens, $i, $count);
                if ($next === null) {
                    continue;
                }

                [$nextIdx, $nextTok] = $next;
                if ($nextTok->text === '{') {
                    $namespace = '';
                    $i = $nextIdx;

                    continue;
                }

                if ($nextTok->id === \T_STRING || $nextTok->id === \T_NAME_QUALIFIED) {
                    $after = self::nextSignificantWithIndex($tokens, $nextIdx, $count);
                    if ($after !== null && ($after[1]->text === ';' || $after[1]->text === '{')) {
                        $namespace = trim($nextTok->text, '\\');
                        $i = $after[0];
                    }
                }

                continue;
            }

            if (! isset(self::CLASSLIKE_TOKENS[$tok->id])) {
                continue;
            }

            $prev = self::previousSignificant($tokens, $i);
            if ($prev !== null && isset(self::DISALLOWED_PREV_TOKENS[$prev->id])) {
                continue;
            }

            $next = self::nextSignificantWithIndex($tokens, $i, $count);
            if ($next === null || $next[1]->id !== \T_STRING) {
                continue;
            }

            $symbols[] = $namespace !== '' ? ($namespace . '\\' . $next[1]->text) : $next[1]->text;
        }

        return $symbols;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function previousSignificant(array $tokens, int $beforeIndex): ?PhpToken
    {
        for ($i = $beforeIndex - 1; $i >= 0; $i--) {
            $tok = $tokens[$i];
            if ($tok->id === \T_WHITESPACE || $tok->id === \T_COMMENT || $tok->id === \T_DOC_COMMENT) {
                continue;
            }

            return $tok;
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     *
     * @return array{0: int, 1: PhpToken}|null
     */
    private static function nextSignificantWithIndex(array $tokens, int $afterIndex, int $count): ?array
    {
        for ($i = $afterIndex + 1; $i < $count; $i++) {
            $tok = $tokens[$i];
            if ($tok->id === \T_WHITESPACE || $tok->id === \T_COMMENT || $tok->id === \T_DOC_COMMENT) {
                continue;
            }

            return [$i, $tok];
        }

        return null;
    }
}
