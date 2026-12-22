<?php

declare(strict_types=1);

namespace Demo\Tests;

use Demo\Camt\CamtParser;
use Demo\Chaos\KillTokens;
use Demo\Idp\TokenIssuer;
use Demo\Import\ArchiveReader;
use Demo\Import\BatchImporter;
use Demo\Import\ImportRepository;
use Demo\Imports\ArchiveInspector;
use Demo\Imports\LoadRunRepository;
use Demo\Imports\RateLimiter;
use Demo\Imports\RunRepository;
use Demo\Infrastructure\Idp\HttpTokenSource;
use Demo\Infrastructure\SharedCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The code rules of slimfony/core apply to the demo too, checked by a machine: to the application and to the test support code alike. */
final class ArchitectureTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}> directory, namespace
     */
    public static function codeBases(): iterable
    {
        yield 'src' => [__DIR__ . '/../src', 'Demo\\'];
        yield 'tests/Support' => [__DIR__ . '/Support', 'Demo\\Tests\\Support\\'];
    }

    /**
     * @return array<string, class-string> file => class name
     */
    private static function classesIn(string $directory, string $namespace): array
    {
        $root = (string) realpath($directory);
        $classes = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                $name = $namespace . str_replace('/', '\\', str_replace('\\', '/', substr($file->getPathname(), \strlen($root) + 1, -4)));
                self::assertTrue(class_exists($name) || interface_exists($name) || enum_exists($name) || trait_exists($name), $name . ' does not match its file name (PSR-4)');
                $classes[$file->getPathname()] = $name;
            }
        }
        self::assertNotSame([], $classes);

        return $classes;
    }

    #[DataProvider('codeBases')]
    public function testEveryFileDeclaresStrictTypes(string $directory, string $namespace): void
    {
        foreach (array_keys(self::classesIn($directory, $namespace)) as $file) {
            self::assertMatchesRegularExpression('/^<\?php\s+declare\(strict_types=1\);/', (string) file_get_contents($file), $file);
        }
    }

    #[DataProvider('codeBases')]
    public function testEveryClassIsFinalOrAbstract(string $directory, string $namespace): void
    {
        foreach (self::classesIn($directory, $namespace) as $name) {
            $class = new \ReflectionClass($name);
            if ($class->isInterface() || $class->isEnum() || $class->isTrait()) {
                continue;
            }
            self::assertTrue($class->isFinal() || $class->isAbstract(), $name . ' must be final (or abstract): composition over inheritance');
        }
    }

    #[DataProvider('codeBases')]
    public function testEveryClassConstantHasANativeType(string $directory, string $namespace): void
    {
        foreach (self::classesIn($directory, $namespace) as $name) {
            foreach (new \ReflectionClass($name)->getReflectionConstants() as $constant) {
                if ($constant->getDeclaringClass()->getName() === $name && !$constant->isEnumCase()) {
                    self::assertTrue($constant->hasType(), \sprintf('%s::%s needs a native type (typed class constants)', $name, $constant->getName()));
                }
            }
        }
    }

    #[DataProvider('codeBases')]
    public function testEveryMethodThatImplementsOrOverridesIsMarkedWithOverride(string $directory, string $namespace): void
    {
        foreach (self::classesIn($directory, $namespace) as $name) {
            $class = new \ReflectionClass($name);
            foreach ($class->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $name || $method->isConstructor() || $method->isPrivate() || ($class->isEnum() && \in_array($method->getName(), ['cases', 'from', 'tryFrom'], true))) {
                    continue;
                }
                $parent = $class->getParentClass();
                $inherited = (false !== $parent && $parent->hasMethod($method->getName()))
                    || array_any($class->getInterfaces(), static fn(\ReflectionClass $interface): bool => $interface->hasMethod($method->getName()));
                if ($inherited) {
                    self::assertNotSame([], $method->getAttributes(\Override::class), \sprintf('%s::%s() needs #[\Override]', $name, $method->getName()));
                }
            }
        }
    }

    #[DataProvider('codeBases')]
    public function testAClassWhoseEveryPropertyIsReadonlyIsAReadonlyClass(string $directory, string $namespace): void
    {
        $offenders = [];
        foreach (self::classesIn($directory, $namespace) as $name) {
            $class = new \ReflectionClass($name);
            if ($class->isInterface() || $class->isEnum() || $class->isTrait() || $class->isReadOnly() || false !== $class->getParentClass()) { // a readonly class cannot extend one that is not
                continue;
            }
            $properties = $class->getProperties();
            if ([] !== $properties && array_all($properties, static fn(\ReflectionProperty $property): bool => $property->isReadOnly())) {
                $offenders[] = $name;
            }
        }
        self::assertSame([], $offenders, 'every property of these classes is readonly: declare the class readonly');
    }

    #[DataProvider('codeBases')]
    public function testNoErrorIsSuppressedWithTheAtOperator(string $directory, string $namespace): void
    {
        foreach (array_keys(self::classesIn($directory, $namespace)) as $file) {
            $suppressed = array_any(\PhpToken::tokenize((string) file_get_contents($file)), static fn(\PhpToken $token): bool => $token->is('@'));
            self::assertFalse($suppressed, $file . ': no @ suppression; use the stream error_mode or check before the call');
        }
    }

    #[DataProvider('codeBases')]
    public function testNoParameterIsImplicitlyNullable(string $directory, string $namespace): void
    {
        foreach (self::classesIn($directory, $namespace) as $name) {
            foreach (new \ReflectionClass($name)->getMethods() as $method) {
                foreach ($method->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    $nullDefault = $parameter->isDefaultValueAvailable() && null === $parameter->getDefaultValue();
                    self::assertFalse($nullDefault && null !== $type && !$type->allowsNull(), \sprintf('%s::%s(): $%s defaults to null, so its type must say ?', $name, $method->getName(), $parameter->getName()));
                }
            }
        }
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function resultsThatMustBeUsed(): iterable
    {
        yield 'the result of an import (null: the batch was not this worker\'s)' => [BatchImporter::class, 'import'];
        yield 'a claimed batch' => [ImportRepository::class, 'claim'];
        yield 'a claimed import run' => [RunRepository::class, 'claim'];
        yield 'a claimed load run' => [LoadRunRepository::class, 'claim'];
        yield 'whether an import run was created' => [RunRepository::class, 'create'];
        yield 'whether a load run was created' => [LoadRunRepository::class, 'create'];
        yield 'the answer of a rate limit' => [RateLimiter::class, 'retryAfter'];
        yield 'an issued token' => [TokenIssuer::class, 'issue'];
        yield 'a token from the identity provider' => [HttpTokenSource::class, 'token'];
        yield 'whether a kill token was added' => [KillTokens::class, 'add'];
        yield 'whether this importer has to die' => [KillTokens::class, 'take'];
        yield 'an inspected upload' => [ArchiveInspector::class, 'inspect'];
        yield 'the files of a ZIP' => [ArchiveReader::class, 'read'];
        yield 'a parsed statement' => [CamtParser::class, 'parse'];
        yield 'a shared value' => [SharedCache::class, 'remember'];
    }

    /**
     * A caller that drops one of these results has a bug (a refused client let through, a claim lost, a check made for nothing): PHP warns.
     *
     * @param class-string $class
     */
    #[DataProvider('resultsThatMustBeUsed')]
    public function testResultsThatMustBeUsedAreMarkedNoDiscard(string $class, string $method): void
    {
        self::assertCount(1, new \ReflectionMethod($class, $method)->getAttributes(\NoDiscard::class), $class . '::' . $method . '() needs #[\NoDiscard]');
    }
}
