<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\Functional\Generator;

use Overblog\GraphQLBundle\Definition\ConfigProcessor\PublicFieldsFilterConfigProcessor;
use Overblog\GraphQLBundle\Generator\Exception\GeneratorException;
use Overblog\GraphQLBundle\Tests\Functional\App\Validator;
use Overblog\GraphQLBundle\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\Validator\Validation;

use function json_decode;

final class TypeGeneratorTest extends TestCase
{
    public function testPublicCallback(): void
    {
        $expected = [
            'data' => [
                'object' => [
                    'name' => 'His name',
                    'privateData' => 'ThisIsPrivate',
                ],
            ],
        ];

        $this->assertResponse('query { object { name privateData } }', $expected, self::USER_ADMIN, 'public');

        $this->assertSame(
            'Cannot query field "privateData" on type "ObjectWithPrivateField".',
            json_decode( // @phpstan-ignore-next-line
                static::query(
                    'query { object { name privateData } }',
                    self::USER_RYAN,
                    'public'
                )->getResponse()->getContent() ?: '',
                true
            )['errors'][0]['message']
        );

        $expectedWithoutPrivateData = $expected;
        unset($expectedWithoutPrivateData['data']['object']['privateData']);

        $this->assertResponse('query { object { name } }', $expectedWithoutPrivateData, self::USER_RYAN, 'public');
    }

    public function testFieldDefaultPublic(): void
    {
        $this->assertSame(
            'Cannot query field "other" on type "ObjectWithPrivateField".',
            json_decode( // @phpstan-ignore-next-line
                static::query(
                    'query { object { name other } }',
                    self::USER_RYAN,
                    'public'
                )->getResponse()->getContent() ?: '',
                true
            )['errors'][0]['message']
        );
    }

    public function testPublicFieldsAreRebuiltAfterReset(): void
    {
        $client = static::createClient(['test_case' => 'public']);
        $client->disableReboot();

        $client->setServerParameters([
            'PHP_AUTH_USER' => self::USER_ADMIN,
            'PHP_AUTH_PW' => self::DEFAULT_PASSWORD,
        ]);
        $client->request('GET', '/', ['query' => 'query { object { name privateData } }']);
        /** @var array{data: array{object: array{name: string, privateData: string}}} $response */
        $response = json_decode($client->getResponse()->getContent() ?: '', true);
        $this->assertSame('ThisIsPrivate', $response['data']['object']['privateData']);

        /** @var \Symfony\Contracts\Service\ResetInterface $resetter */
        $resetter = static::getContainer()->get('services_resetter');
        $resetter->reset();

        $client->setServerParameters([
            'PHP_AUTH_USER' => self::USER_RYAN,
            'PHP_AUTH_PW' => self::DEFAULT_PASSWORD,
        ]);
        $client->request('GET', '/', ['query' => 'query { object { name privateData } }']);
        /** @var array{errors: array{0: array{message: string}}} $response */
        $response = json_decode($client->getResponse()->getContent() ?: '', true);
        $this->assertSame(
            'Cannot query field "privateData" on type "ObjectWithPrivateField".',
            $response['errors'][0]['message']
        );
    }

    public function testLiteralFalsePublicIsFiltered(): void
    {
        $fields = [
            'hidden' => ['type' => 'String', 'public' => false],
            'visible' => ['type' => 'String'],
        ];

        $this->assertSame(['visible' => ['type' => 'String']], PublicFieldsFilterConfigProcessor::filter($fields));
    }

    public function testPublicBooleanControl(): void
    {
        $expected = [
            'data' => [
                'object' => [
                    'name' => 'His name',
                    'privateData' => 'ThisIsPrivate',
                    'visible' => 'VISIBLE-VALUE',
                ],
            ],
        ];

        $this->assertResponse('query { object { name privateData visible } }', $expected, self::USER_ADMIN, 'public');

        $this->assertSame(
            'Cannot query field "hidden" on type "ObjectWithPrivateField".',
            json_decode( // @phpstan-ignore-next-line
                static::query(
                    'query { object { hidden } }',
                    self::USER_ADMIN,
                    'public'
                )->getResponse()->getContent() ?: '',
                true
            )['errors'][0]['message']
        );

        $expectedIntrospection = [
            'data' => [
                '__type' => [
                    'fields' => [
                        ['name' => 'name'],
                        ['name' => 'privateData'],
                        ['name' => 'visible'],
                    ],
                ],
            ],
        ];

        $this->assertResponse(
            'query { __type(name: "ObjectWithPrivateField") { fields { name } } }',
            $expectedIntrospection,
            self::USER_ADMIN,
            'public'
        );
    }

    public function testFieldsDefaultPublicBooleanControl(): void
    {
        $this->assertSame(
            'Cannot query field "hidden" on type "ObjectWithDefaultHiddenFields".',
            json_decode( // @phpstan-ignore-next-line
                static::query(
                    'query { objectWithDefaultHiddenFields { hidden } }',
                    self::USER_RYAN,
                    'public'
                )->getResponse()->getContent() ?: '',
                true
            )['errors'][0]['message']
        );

        $expected = [
            'data' => [
                'objectWithDefaultHiddenFields' => [
                    'visible' => 'VISIBLE-VALUE',
                ],
            ],
        ];

        $this->assertResponse(
            'query { objectWithDefaultHiddenFields { visible } }',
            $expected,
            self::ANONYMOUS_USER,
            'public'
        );
    }

    /**
     * Defining the `cascade` validation option on scalar types
     * should throw an exception.
     */
    public function testCascadeOnScalarasThrowsException(): void
    {
        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('Cascade validation cannot be applied to built-in types.');

        parent::setUp();
        static::bootKernel(['test_case' => 'cascadeOnScalars']);
    }

    /**
     * Defining a validation constraint which doesn't exist should
     * throw an exception.
     */
    public function testNonExistentConstraintThrowsException(): void
    {
        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage("Constraint class 'Symfony\Component\Validator\Constraints\BlahBlah' doesn't exist.");

        parent::setUp();
        static::bootKernel(['test_case' => 'nonexistentConstraint']);
    }

    /**
     * Injecting the `validator` constraint into a resolver without having
     * any constraints defined in the type should throw an exception.
     */
    public function testInjectValidatorWithoutConstraintsThrowsException(): void
    {
        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('Unable to inject an instance of the InputValidator. No validation constraints provided. Please remove the "validator" argument from the list of dependencies of your resolver or provide validation configs.');

        parent::setUp();
        static::bootKernel(['test_case' => 'validatorWithoutConstraints']);
    }

    /**
     * In generated type definitions:
     *  1. Custom constraints should be used by FQCN, to ensure no namespace conflicts occur
     *  2. Default Symfony validators should be used with aliased namespace to ensure that no
     *     namespace conflicts occur with Graphql bundle classes (Type for example).
     */
    #[Group('separateProcess')]
    #[RunInSeparateProcess]
    public function testConflictingValidatorNamespaces(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('Symfony validator component is not installed');
        }

        parent::setUp();
        $kernel = static::bootKernel(['test_case' => 'conflictingValidatorNamespaces']);

        // this is the part is why we must make this test run in separate process
        $query = <<<'EOF'
            mutation {
              conflictingValidatorNamespaces(test: "123", test2: "1", test3: "4")
            }
            EOF;

        $response = static::query(
            $query,
            self::USER_RYAN,
            'conflictingValidatorNamespaces',
            method: 'POST'
        )->getResponse()->getContent();

        $this->assertEquals('{"data":{"conflictingValidatorNamespaces":true}}', $response);
        // end part

        // Validate definition file
        /** @var string $definitionFile */
        $definitionFile = file_get_contents($kernel->getCacheDir().'/overblog/graphql-bundle/__definitions__/MutationType.php');

        $this->assertStringContainsString(
            'use Symfony\Component\Validator\Constraints as SymfonyConstraints;',
            $definitionFile,
            'Generated definition file should contain import of Symfony\Component\Validator\Constraints aliased as SymfonyConstraints'
        );
        $this->assertStringNotContainsString(
            'use '.Validator\CustomValidator1\Constraint::class,
            $definitionFile,
            'Generated definition file should not contain imports of custom constraints, FQCN should be used instead'
        );
        $this->assertStringNotContainsString(
            'use '.Validator\CustomValidator2\Constraint::class,
            $definitionFile,
            'Generated definition file should not contain imports of custom constraints, FQCN should be used instead'
        );
    }
}
