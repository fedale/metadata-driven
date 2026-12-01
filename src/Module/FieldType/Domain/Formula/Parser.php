<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula;

use App\Module\FieldType\Domain\Formula\Node\Binary;
use App\Module\FieldType\Domain\Formula\Node\Call;
use App\Module\FieldType\Domain\Formula\Node\FieldRef;
use App\Module\FieldType\Domain\Formula\Node\Literal;
use App\Module\FieldType\Domain\Formula\Node\Node;
use App\Module\FieldType\Domain\Formula\Node\Unary;
use App\Shared\Message\Message;

/**
 * Reads a formula into a tree (docs/internal/computed-fields-plan.md, "The formula language").
 *
 * Values: numbers (12, 0.5), texts ("open", a quote doubled inside: "say ""hi"""), true, false,
 * null, fields ({price}), function calls (round({net}, 2)), parentheses. Operators, loosest first:
 * or; and; not; = <> < <= > >= (two values at a time); &; + -; * / %; a minus before a value.
 * Names of functions and words are read in any case.
 */
final class Parser
{
    public const int MAX_LENGTH = 2000;

    /** Parentheses, calls and operators nested deeper are refused: the recursion stays shallow. */
    private const int MAX_DEPTH = 32;

    private const array COMPARISONS = ['=', '<>', '<', '<=', '>', '>='];

    /** @var list<array{kind: string, value: string, offset: int}> */
    private array $tokens = [];

    private int $position = 0;

    private int $depth = 0;

    private string $source = '';

    /**
     * @throws FormulaError
     */
    public function parse(string $source): Node
    {
        if (mb_strlen($source) > self::MAX_LENGTH) {
            throw new FormulaError(new Message('formula.too_long', 'A formula has %max% characters at most.', ['max' => self::MAX_LENGTH]), 1, 1);
        }
        $this->source = $source;
        $this->tokens = $this->tokenize($source);
        $this->position = 0;
        $this->depth = 0;
        if ('end' === $this->peek()['kind']) {
            throw new FormulaError(new Message('formula.empty', 'The formula is empty.'), 1, 1);
        }
        $node = $this->expression();
        $this->expectEnd();

        return $node;
    }

    private function expression(): Node
    {
        if (++$this->depth > self::MAX_DEPTH) {
            throw $this->error($this->peek()['offset'], static fn (string $at): Message => new Message('formula.too_deep', 'The formula nests too deep at %at%.', ['at' => $at]));
        }
        $node = $this->or();
        --$this->depth;

        return $node;
    }

    private function or(): Node
    {
        $node = $this->and();
        while ($this->isWord('or')) {
            $offset = $this->next()['offset'];
            $node = new Binary('or', $node, $this->and(), $offset);
        }

        return $node;
    }

    private function and(): Node
    {
        $node = $this->not();
        while ($this->isWord('and')) {
            $offset = $this->next()['offset'];
            $node = new Binary('and', $node, $this->not(), $offset);
        }

        return $node;
    }

    private function not(): Node
    {
        if ($this->isWord('not')) {
            $offset = $this->next()['offset'];

            return new Unary('not', $this->not(), $offset);
        }

        return $this->comparison();
    }

    private function comparison(): Node
    {
        $node = $this->concatenation();
        if ($this->isOperator(...self::COMPARISONS)) {
            $token = $this->next();
            $node = new Binary($token['value'], $node, $this->concatenation(), $token['offset']);
            if ($this->isOperator(...self::COMPARISONS)) {
                throw $this->error($this->peek()['offset'], static fn (string $at): Message => new Message('formula.chained_comparison', 'Compare two values at a time at %at%: join the comparisons with "and".', ['at' => $at]));
            }
        }

        return $node;
    }

    private function concatenation(): Node
    {
        $node = $this->additive();
        while ($this->isOperator('&')) {
            $offset = $this->next()['offset'];
            $node = new Binary('&', $node, $this->additive(), $offset);
        }

        return $node;
    }

    private function additive(): Node
    {
        $node = $this->multiplicative();
        while ($this->isOperator('+', '-')) {
            $token = $this->next();
            $node = new Binary($token['value'], $node, $this->multiplicative(), $token['offset']);
        }

        return $node;
    }

    private function multiplicative(): Node
    {
        $node = $this->unary();
        while ($this->isOperator('*', '/', '%')) {
            $token = $this->next();
            $node = new Binary($token['value'], $node, $this->unary(), $token['offset']);
        }

        return $node;
    }

    private function unary(): Node
    {
        if ($this->isOperator('-')) {
            $offset = $this->next()['offset'];

            return new Unary('-', $this->unary(), $offset);
        }

        return $this->primary();
    }

    private function primary(): Node
    {
        $token = $this->next();

        return match ($token['kind']) {
            'number' => new Literal(FormulaType::Number, $token['value'], $token['offset']),
            'text' => new Literal(FormulaType::Text, $token['value'], $token['offset']),
            'field' => new FieldRef($token['value'], $token['offset']),
            'word' => $this->word($token),
            '(' => $this->parenthesized(),
            'end' => throw $this->error($token['offset'], static fn (string $at): Message => new Message('formula.unexpected_end', 'The formula ends too soon at %at%.', ['at' => $at])),
            default => throw $this->unexpected($token),
        };
    }

    /**
     * @param array{kind: string, value: string, offset: int} $token
     */
    private function word(array $token): Node
    {
        $word = strtolower($token['value']);

        return match (true) {
            'true' === $word, 'false' === $word => new Literal(FormulaType::Boolean, 'true' === $word, $token['offset']),
            'null' === $word => new Literal(FormulaType::Null, null, $token['offset']),
            '(' === $this->peek()['kind'] => $this->call($word, $token['offset']),
            default => throw $this->unexpected($token),
        };
    }

    private function call(string $name, int $offset): Node
    {
        $this->next();
        $arguments = [];
        if (')' !== $this->peek()['kind']) {
            $arguments[] = $this->expression();
            while (',' === $this->peek()['kind']) {
                $this->next();
                $arguments[] = $this->expression();
            }
        }
        $this->expect(')');

        return new Call($name, $arguments, $offset);
    }

    private function parenthesized(): Node
    {
        $node = $this->expression();
        $this->expect(')');

        return $node;
    }

    private function expect(string $kind): void
    {
        $token = $this->next();
        if ($kind !== $token['kind']) {
            throw 'end' === $token['kind'] ? $this->error($token['offset'], static fn (string $at): Message => new Message('formula.unexpected_end', 'The formula ends too soon at %at%.', ['at' => $at])) : $this->unexpected($token);
        }
    }

    private function expectEnd(): void
    {
        $token = $this->peek();
        if ('end' !== $token['kind']) {
            throw $this->unexpected($token);
        }
    }

    /**
     * @param array{kind: string, value: string, offset: int} $token
     */
    private function unexpected(array $token): FormulaError
    {
        $shown = match ($token['kind']) {
            'text' => '"'.$token['value'].'"',
            'field' => '{'.$token['value'].'}',
            default => $token['value'],
        };

        return $this->error($token['offset'], static fn (string $at): Message => new Message('formula.unexpected', 'Unexpected %token% at %at%.', ['token' => $shown, 'at' => $at]));
    }

    /** @phpstan-impure the current token moves as the formula is read */
    private function isWord(string $word): bool
    {
        $token = $this->peek();

        return 'word' === $token['kind'] && $word === strtolower($token['value']);
    }

    /** @phpstan-impure */
    private function isOperator(string ...$operators): bool
    {
        $token = $this->peek();

        return 'operator' === $token['kind'] && \in_array($token['value'], $operators, true);
    }

    /**
     * @return array{kind: string, value: string, offset: int}
     */
    private function peek(): array
    {
        return $this->tokens[$this->position];
    }

    /**
     * @return array{kind: string, value: string, offset: int}
     */
    private function next(): array
    {
        $token = $this->tokens[$this->position];
        if ('end' !== $token['kind']) {
            ++$this->position;
        }

        return $token;
    }

    /**
     * @param \Closure(string): Message $message
     */
    private function error(int $offset, \Closure $message): FormulaError
    {
        return FormulaError::at($this->source, $offset, $message);
    }

    /**
     * @return list<array{kind: string, value: string, offset: int}>
     */
    private function tokenize(string $source): array
    {
        $tokens = [];
        $length = \strlen($source);
        $offset = 0;
        while ($offset < $length) {
            $rest = substr($source, $offset);
            if (1 === preg_match('/^\s+/', $rest, $match)) {
                $offset += \strlen($match[0]);
                continue;
            }
            $start = $offset;
            if (1 === preg_match('/^\d+(\.\d+)?/', $rest, $match)) {
                $tokens[] = ['kind' => 'number', 'value' => $match[0], 'offset' => $start];
                $offset += \strlen($match[0]);
            } elseif ('"' === $rest[0]) {
                if (1 !== preg_match('/^"((?:[^"]|"")*)"/s', $rest, $match)) {
                    throw $this->error($start, static fn (string $at): Message => new Message('formula.unclosed_text', 'A text is not closed at %at%.', ['at' => $at]));
                }
                $tokens[] = ['kind' => 'text', 'value' => str_replace('""', '"', $match[1]), 'offset' => $start];
                $offset += \strlen($match[0]);
            } elseif ('{' === $rest[0]) {
                if (1 !== preg_match('/^\{\s*([a-z][a-z0-9_]*)\s*\}/', $rest, $match)) {
                    throw $this->error($start, static fn (string $at): Message => new Message('formula.bad_field', 'A field is written {name}, in lower case, at %at%.', ['at' => $at]));
                }
                $tokens[] = ['kind' => 'field', 'value' => $match[1], 'offset' => $start];
                $offset += \strlen($match[0]);
            } elseif (1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', $rest, $match)) {
                $tokens[] = ['kind' => 'word', 'value' => $match[0], 'offset' => $start];
                $offset += \strlen($match[0]);
            } elseif (1 === preg_match('/^(<=|>=|<>|[-+*\/%&=<>])/', $rest, $match)) {
                $tokens[] = ['kind' => 'operator', 'value' => $match[0], 'offset' => $start];
                $offset += \strlen($match[0]);
            } elseif (\in_array($rest[0], ['(', ')', ','], true)) {
                $tokens[] = ['kind' => $rest[0], 'value' => $rest[0], 'offset' => $start];
                ++$offset;
            } else {
                $character = mb_substr($rest, 0, 1);
                throw $this->error($start, static fn (string $at): Message => new Message('formula.unknown_character', 'Unknown character "%character%" at %at%.', ['character' => $character, 'at' => $at]));
            }
        }
        $tokens[] = ['kind' => 'end', 'value' => '', 'offset' => $length];

        return $tokens;
    }
}
