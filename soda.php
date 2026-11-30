<?php

declare(strict_types=1);

use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Architecture\ForbiddenDependencies;
use Cosmira\Soda\Rules\Architecture\NoReflection;
use Cosmira\Soda\Rules\Architecture\NoStaticMutableProperties;
use Cosmira\Soda\Rules\Documentation\NoVacuousDocblocks;
use Cosmira\Soda\Rules\Structure\MaxClassLength;
use Cosmira\Soda\Rules\Structure\MaxEffectiveClassLength;
use Cosmira\Soda\Rules\Structure\MaxEffectiveMethodsPerClass;
use Cosmira\Soda\Rules\Structure\MaxEfferentCoupling;
use Cosmira\Soda\Rules\Structure\MaxFileLoc;
use Cosmira\Soda\Rules\Structure\MaxMethodsPerClass;
use Cosmira\Soda\Rules\Structure\MaxPublicMethods;
use Cosmira\Soda\Rules\Usage\NoUnusedParameters;
use Cosmira\Strangler\ControllerContract;

return Soda::configure()
    ->withPaths([__DIR__.'/src'])
    ->with([
        ...array_map(
            static fn ($rule) => $rule instanceof NoUnusedParameters
                ? new NoUnusedParameters(contracts: [
                    ControllerContract::class.'::configure',
                    ControllerContract::class.'::collectionPages',
                    ControllerContract::class.'::nativeRelations',
                    ControllerContract::class.'::responseFields',
                    ControllerContract::class.'::responseAttributes',
                    ControllerContract::class.'::responseAfter',
                    ControllerContract::class.'::responseProjection',
                    ControllerContract::class.'::responseResult',
                    ControllerContract::class.'::validateResponse',
                    ControllerContract::class.'::validationErrors',
                ])
                : $rule,
            array_map(
                static fn ($rule) => match (true) {
                    // These classes expose the released fluent API and Yii extension points.
                    $rule instanceof MaxPublicMethods => (new MaxPublicMethods(21))->exclude([
                        __DIR__.'/src/Strangler.php', __DIR__.'/src/ControllerContract.php',
                    ]),
                    $rule instanceof MaxClassLength,
                    $rule instanceof MaxFileLoc,
                    $rule instanceof MaxMethodsPerClass,
                    $rule instanceof MaxEffectiveClassLength,
                    $rule instanceof MaxEffectiveMethodsPerClass => $rule->exclude([
                        __DIR__.'/src/Strangler.php',
                    ]),
                    // Yii configuration, request dispatch and transport join these dependencies.
                    $rule instanceof MaxEfferentCoupling => $rule->exclude([
                        __DIR__.'/src/Strangler.php', __DIR__.'/src/ControllerContract.php',
                        __DIR__.'/src/StranglerProxy.php', __DIR__.'/src/UpstreamTransport.php',
                    ]),
                    // Validate the generator callback without executing application code.
                    $rule instanceof NoReflection => $rule->exclude([__DIR__.'/src/Strangler.php']),
                    default                       => $rule,
                },
                RuleCatalog::standard(),
            ),
        ),
        new ForbiddenDependencies([
            'Cosmira\\Strangler' => [
                'App', 'strangler', 'Illuminate', 'Symfony', 'Cosmira\\Strangler\\Tests',
            ],
            'Cosmira\\Strangler\\Schema' => [
                'GuzzleHttp', 'Psr\\Http', 'Cosmira\\Strangler\\Internal',
                'CActiveRecord', 'CController', 'Yii',
                'Cosmira\\Strangler\\ControllerContract',
                'Cosmira\\Strangler\\Strangler',
                'Cosmira\\Strangler\\Query',
            ],
            'Cosmira\\Strangler\\Response' => [
                'CActiveRecord', 'CController', 'Yii',
                'Cosmira\\Strangler\\ControllerContract',
                'Cosmira\\Strangler\\Strangler',
                'Cosmira\\Strangler\\Query',
                'Cosmira\\Strangler\\StranglerProxy',
                'Cosmira\\Strangler\\YiiRuntime',
                'Cosmira\\Strangler\\Internal',
            ],
            'Cosmira\\Strangler\\Internal\\Payload' => [
                'GuzzleHttp', 'Psr\\Http',
            ],
        ]),
        new NoStaticMutableProperties(),
        new NoVacuousDocblocks(),
    ]);
