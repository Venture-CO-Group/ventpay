<?php

declare(strict_types=1);

namespace Tests\Support\Sdk;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * TypeScript types from `docs/openapi/ventpay-v1.yaml` (M5.2b; owner's
 * decision of 2026-09-24: ventPay generates, the SDK repository takes the
 * file over).
 *
 * A development tool, not application code: it runs from `make sdk-types`
 * and from the contract test that fails when the committed file and the
 * specification drift apart. No new dependency — the YAML parser the
 * contract tests already use.
 *
 * Deliberately small: what the /v1 document actually uses — objects,
 * required fields, nullable, enums, arrays, references, allOf and maps — and
 * a refusal for anything else, so a construct it does not understand is a
 * failure here, not a silently wrong type in every consuming app.
 */
final class OpenApiTypeScript
{
    public static function fromFile(string $path): string
    {
        $source = (string) file_get_contents($path);

        /** @var array<string, mixed> $spec */
        $spec = Yaml::parse($source);

        return (new self)->render($spec, hash('sha256', $source));
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function render(array $spec, string $hash): string
    {
        /** @var array<string, array<string, mixed>> $schemas */
        $schemas = $spec['components']['schemas'] ?? [];

        $out = [
            '// GENERATED from docs/openapi/ventpay-v1.yaml — do not edit by hand.',
            '// Regenerate with `make sdk-types`; tests/Contract/SdkTypesInSyncTest.php',
            '// fails when this file and the specification drift apart.',
            '//',
            '// Money is always { amount_minor: integer, currency }: never a float.',
            "// Source: {$hash}",
            '',
            "export const VENTPAY_OPENAPI_SHA256 = '{$hash}'",
            '',
        ];

        foreach ($schemas as $name => $schema) {
            $out[] = $this->doc($schema, '');
            $out[] = ($this->isObject($schema) && ! isset($schema['allOf']))
                ? "export interface {$name} ".$this->objectBody($schema, '')
                : "export type {$name} = ".$this->type($schema, '');
            $out[] = '';
        }

        $out[] = '/** Every /v1 operation, by its operationId. */';
        $out[] = 'export const operations = {';

        /** @var array<string, array<string, mixed>> $paths */
        $paths = $spec['paths'] ?? [];

        foreach ($paths as $path => $methods) {
            foreach ($methods as $method => $operation) {
                if (! is_array($operation) || ! isset($operation['operationId'])) {
                    continue;
                }

                $out[] = sprintf("  %s: { method: '%s', path: '%s' },", $operation['operationId'], strtoupper((string) $method), $path);
            }
        }

        $out[] = '} as const';
        $out[] = '';
        $out[] = 'export type OperationId = keyof typeof operations';
        $out[] = '';

        return implode("\n", array_filter($out, fn (?string $line): bool => $line !== null));
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function type(array $schema, string $indent): string
    {
        $nullable = ($schema['nullable'] ?? false) === true;
        $types = $schema['type'] ?? null;

        if (is_array($types)) {
            $nullable = $nullable || in_array('null', $types, true);
            $types = array_values(array_filter($types, fn ($t): bool => $t !== 'null'));

            if (count($types) !== 1) {
                throw new RuntimeException('Only one non-null type per schema is supported.');
            }

            $types = $types[0];
        }

        $base = match (true) {
            isset($schema['$ref']) => $this->refName((string) $schema['$ref']),
            isset($schema['allOf']) => implode(' & ', array_map(fn (array $part): string => $this->type($part, $indent), $schema['allOf'])),
            isset($schema['enum']) => implode(' | ', array_map(fn ($v): string => is_string($v) ? "'".addslashes($v)."'" : json_encode($v, JSON_THROW_ON_ERROR), $schema['enum'])),
            $types === 'string' => 'string',
            $types === 'integer', $types === 'number' => 'number',
            $types === 'boolean' => 'boolean',
            $types === 'array' => $this->arrayOf($schema, $indent),
            $types === 'object' || isset($schema['properties']) || isset($schema['additionalProperties']) => $this->objectType($schema, $indent),
            default => throw new RuntimeException('Unsupported schema: '.json_encode($schema, JSON_THROW_ON_ERROR)),
        };

        // Parentheses only where they change the meaning: `A | B | null` reads
        // the same either way, `A & B | null` does not.
        if ($nullable && str_contains($base, ' & ')) {
            $base = "({$base})";
        }

        return $nullable ? "{$base} | null" : $base;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function arrayOf(array $schema, string $indent): string
    {
        $items = $schema['items'] ?? throw new RuntimeException('An array schema needs items.');
        $inner = $this->type($items, $indent);

        return str_contains($inner, ' ') && ! str_starts_with($inner, '{') ? "Array<{$inner}>" : "{$inner}[]";
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function objectType(array $schema, string $indent): string
    {
        if (! isset($schema['properties'])) {
            $additional = $schema['additionalProperties'] ?? true;

            return 'Record<string, '.(is_array($additional) ? $this->type($additional, $indent) : 'unknown').'>';
        }

        return $this->objectBody($schema, $indent);
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function objectBody(array $schema, string $indent): string
    {
        /** @var array<string, array<string, mixed>> $properties */
        $properties = $schema['properties'] ?? [];
        /** @var list<string> $required */
        $required = $schema['required'] ?? [];
        $inner = $indent.'  ';
        $lines = ['{'];

        foreach ($properties as $property => $definition) {
            $doc = $this->doc($definition, $inner);

            if ($doc !== null) {
                $lines[] = $doc;
            }

            $optional = in_array($property, $required, true) ? '' : '?';
            $lines[] = "{$inner}{$property}{$optional}: ".$this->type($definition, $inner);
        }

        if (is_array($schema['additionalProperties'] ?? null)) {
            $lines[] = "{$inner}[key: string]: ".$this->type($schema['additionalProperties'], $inner);
        }

        $lines[] = $indent.'}';

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function isObject(array $schema): bool
    {
        return ($schema['type'] ?? null) === 'object' && isset($schema['properties']) && ! ($schema['nullable'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function doc(array $schema, string $indent): ?string
    {
        $text = trim(preg_replace('/\s+/', ' ', (string) ($schema['description'] ?? '')) ?? '');

        if ($text === '') {
            return null;
        }

        return $indent.'/** '.str_replace('*/', '*\/', $text).' */';
    }

    private function refName(string $ref): string
    {
        if (! str_starts_with($ref, '#/components/schemas/')) {
            throw new RuntimeException("Only local schema references are supported: {$ref}");
        }

        return substr($ref, strlen('#/components/schemas/'));
    }
}
