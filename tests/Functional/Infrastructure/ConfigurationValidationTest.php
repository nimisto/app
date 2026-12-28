<?php

declare(strict_types=1);

namespace App\Tests\Functional\Infrastructure;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class ConfigurationValidationTest extends KernelTestCase
{
    public function testSymfonyContainerCompiles(): void
    {
        self::bootKernel();

        $this->assertNotNull(self::getContainer());
    }

    public function testRequiredEnvVarsPresent(): void
    {
        self::bootKernel();

        $requiredParams = ['APP_SECRET', 'DATABASE_URL'];

        foreach ($requiredParams as $var) {
            $value = $_ENV[$var] ?? $_SERVER[$var] ?? getenv($var);
            $this->assertNotEmpty($value, "Required env var $var is not set");
        }
    }

    #[DataProvider('translationFileProvider')]
    public function testTranslationFilesAreValidYaml(string $filePath): void
    {
        try {
            Yaml::parseFile($filePath);
            $this->addToAssertionCount(1);
        } catch (ParseException $e) {
            $this->fail("Invalid YAML in $filePath: " . $e->getMessage());
        }
    }

    public static function translationFileProvider(): array
    {
        $dir = __DIR__ . '/../../../translations';

        if (!is_dir($dir)) {
            return ['skip' => [__FILE__]]; // fallback – won't fail
        }

        $finder = new Finder();
        $finder->files()->in($dir)->name('*.yaml');

        $cases = [];
        foreach ($finder as $file) {
            $cases[$file->getFilename()] = [$file->getRealPath()];
        }

        return $cases;
    }

    public function testAllTranslationDomainsHaveAllLocales(): void
    {
        $dir = __DIR__ . '/../../../translations';
        $domains = ['messages', 'validators', 'emails'];
        $locales = ['en', 'ru', 'de', 'es', 'tr', 'cs'];

        foreach ($domains as $domain) {
            foreach ($locales as $locale) {
                $file = "{$dir}/{$domain}.{$locale}.yaml";
                $this->assertFileExists($file, "Missing translation: {$domain}.{$locale}.yaml");
            }
        }
    }

    public function testAllRoutesHaveValidControllers(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get('router');
        $routes = $router->getRouteCollection();

        $invalid = [];

        foreach ($routes as $name => $route) {
            if (str_starts_with($name, '_')) {
                continue; // skip internal routes
            }

            $controller = $route->getDefault('_controller');

            if ($controller === null) {
                continue; // some routes (redirects) have no controller
            }

            // Controller format: App\Controller\Foo::method
            if (str_contains($controller, '::')) {
                [$class, $method] = explode('::', $controller);

                if (!class_exists($class)) {
                    $invalid[] = "{$name}: class {$class} not found";
                } elseif (!method_exists($class, $method)) {
                    $invalid[] = "{$name}: method {$class}::{$method} not found";
                }
            }
        }

        $this->assertSame([], $invalid, "Routes with invalid controllers:\n" . implode("\n", $invalid));
    }
}
