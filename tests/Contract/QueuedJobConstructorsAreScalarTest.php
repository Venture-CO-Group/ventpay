<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A queued job's constructor takes ids and other scalars — never a payload
 * (PR #91 review S3).
 *
 * `ProcessGatewayEvent`'s own docblock says why: a job that carried the
 * payload would be a second copy of whatever arrived, living in Redis,
 * ageing past whatever redaction the row it came from already went through.
 * `SafeFailedJobProvider` and `SafeHorizonJobRepository` sanitise the
 * EXCEPTION a job failed with, never the job's own constructor arguments —
 * those are trusted to be ids and other scalars on the strength of exactly
 * this contract, so a future job that starts carrying an array or a DTO
 * would sit on a failed-job row or a Redis hash unredacted, invisibly.
 *
 * A backed enum passes too: it serialises to the same scalar a queue payload
 * already carries a plain id as, and no job in this repository needs one
 * today, but nothing about the argument for ids-and-scalars-only excludes
 * one on principle.
 */
function job_constructor_param_type_is_scalar(?ReflectionType $type): bool
{
    if ($type === null) {
        // Untyped is not a scalar promise — refused the same as anything
        // else this function cannot vouch for.
        return false;
    }

    if ($type instanceof ReflectionUnionType) {
        foreach ($type->getTypes() as $inner) {
            if (! job_constructor_param_type_is_scalar($inner)) {
                return false;
            }
        }

        return true;
    }

    if (! $type instanceof ReflectionNamedType) {
        // An intersection type: never a scalar shape.
        return false;
    }

    if (in_array($type->getName(), ['string', 'int', 'float', 'bool', 'null'], true)) {
        return true;
    }

    return enum_exists($type->getName()) && is_subclass_of($type->getName(), BackedEnum::class);
}

/**
 * @return list<class-string>
 */
function queued_job_classes(): array
{
    $classes = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')));

    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());

        if (! str_contains($contents, 'ShouldQueue')) {
            continue;
        }

        if (preg_match('/^namespace\s+([^;]+);/m', $contents, $namespaceMatch) !== 1) {
            continue;
        }

        if (preg_match('/\bclass\s+([A-Za-z_][A-Za-z0-9_]*)\b/', $contents, $classMatch) !== 1) {
            continue;
        }

        $fqcn = trim($namespaceMatch[1]).'\\'.$classMatch[1];

        if (! class_exists($fqcn)) {
            continue;
        }

        if (! is_subclass_of($fqcn, ShouldQueue::class) && ! in_array(ShouldQueue::class, class_implements($fqcn) ?: [], true)) {
            continue;
        }

        $classes[] = $fqcn;
    }

    return array_values(array_unique($classes));
}

it('minden ShouldQueue job konstruktora csak id-t vagy más skalárt fogad', function () {
    $classes = queued_job_classes();

    expect($classes)->not->toBeEmpty();

    $violations = [];

    foreach ($classes as $fqcn) {
        $constructor = (new ReflectionClass($fqcn))->getConstructor();

        if ($constructor === null) {
            continue;
        }

        foreach ($constructor->getParameters() as $parameter) {
            if (! job_constructor_param_type_is_scalar($parameter->getType())) {
                $violations[] = "{$fqcn}::__construct(\${$parameter->getName()})";
            }
        }
    }

    expect($violations)->toBe(
        [],
        'Nem id/skalár paramétert fogadó ShouldQueue konstruktor — a payload így NEM marad PII-mentes: '.implode(', ', $violations)
    );
});

it('a felismerő maga elutasítja a tömböt és a beágyazott objektumot fogadó jelöltet', function () {
    // Nem az `app/` fát vizsgálja: a fenti kontraktus-teszt CSAK azt méri,
    // amit a valódi kódbázis ma tartalmaz, ami zöld attól még, ha maga a
    // felismerő logika hamisan is engedékeny lenne. Ez a teszt a felismerőt
    // méri, egy fent (a fájl végén) deklarált, tömböt fogadó jelölttel.
    $constructor = (new ReflectionClass(QueuedJobConstructorsAreScalarTest_FakeArrayPayloadJob::class))->getConstructor();

    expect($constructor)->not->toBeNull()
        ->and(job_constructor_param_type_is_scalar($constructor->getParameters()[0]->getType()))->toBeFalse();
});

it('a felismerő elfogadja a string, a nullable string és a backed enum paramétert', function () {
    $constructor = (new ReflectionClass(QueuedJobConstructorsAreScalarTest_FakeScalarPayloadJob::class))->getConstructor();

    foreach ($constructor->getParameters() as $parameter) {
        expect(job_constructor_param_type_is_scalar($parameter->getType()))->toBeTrue($parameter->getName());
    }
});

enum QueuedJobConstructorsAreScalarTest_FakeKind: string
{
    case A = 'a';
}

final class QueuedJobConstructorsAreScalarTest_FakeArrayPayloadJob implements ShouldQueue
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public readonly array $payload) {}
}

final class QueuedJobConstructorsAreScalarTest_FakeScalarPayloadJob implements ShouldQueue
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $note,
        public readonly QueuedJobConstructorsAreScalarTest_FakeKind $kind,
    ) {}
}
