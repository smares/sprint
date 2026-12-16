<?php

use Rector\CodingStyle\Rector\Catch_\CatchExceptionNameMatchingTypeRector;
use Rector\CodingStyle\Rector\String_\UseClassKeywordForClassNameResolutionRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector;
use RectorLaravel\Rector\ClassMethod\ScopeNamedClassMethodToScopeAttributedClassMethodRector;
use RectorLaravel\Rector\FuncCall\AppToResolveRector;
use RectorLaravel\Rector\FuncCall\RemoveDumpDataDeadCodeRector;
use RectorLaravel\Rector\MethodCall\AssertSeeToAssertSeeHtmlRector;
use RectorLaravel\Rector\MethodCall\DateWhereClauseToShorthandRector;
use RectorLaravel\Rector\MethodCall\ReverseConditionableMethodCallRector;
use RectorLaravel\Rector\MethodCall\WhereNullComparisonToWhereNullRector;
use RectorLaravel\Rector\MethodCall\WhereToWhereLikeRector;
use RectorLaravel\Rector\StaticCall\CarbonToDateFacadeRector;
use RectorLaravel\Set\LaravelSetList;
use RectorLaravel\Set\Packages\Faker\FakerSetList;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/app',
        __DIR__.'/bootstrap/app.php',
        __DIR__.'/config',
        __DIR__.'/database',
        __DIR__.'/routes',
        __DIR__.'/tests',
    ])
    // Inside the project, ignored by git. Rector keys each entry by the file's contents, so it cannot answer for a file
    // that has changed since.
    ->withCache(__DIR__.'/.rector-cache')
    ->withComposerBased(laravel: true)
    ->withFluentCallNewLine()
    // Left off: typeDeclarationDocblocks (still experimental) and the named arguments.
    ->withPreparedSets(
        carbon: true,
        codeQuality: true,
        codingStyle: true,
        deadCode: true,
        laravelCollection: true,
        laravelTesting: true,
        laravelTypeDeclarations: true,
        privatization: true,
        rectorPreset: true,
        typeDeclarations: true,
    )
    ->withPhpSets(php83: true)
    // Laravel's sets beyond its version upgrades. Left off:
    // - typed config() calls: config()->string() and the like throw where a value is unset or of another type
    //   (no VAPID key, a test setting a chance of 1), which a cast takes as it is;
    // - static to injection: facades and helpers would become constructor arguments;
    // - factories: HasFactory on models without a factory;
    // - Eloquent's magic methods through query(): the code calls them statically (Task::where()), not through query();
    // - container strings to class names: the contracts lack methods the strings resolve to (Translator's addLines());
    // - legacy factories: nothing from before Laravel 8 is left to migrate.
    ->withSets([
        LaravelSetList::LARAVEL_ARRAYACCESS_TO_METHOD_CALL,
        LaravelSetList::LARAVEL_ARRAY_STR_FUNCTION_TO_STATIC_CALL,
        LaravelSetList::LARAVEL_CODE_QUALITY,
        LaravelSetList::LARAVEL_FACADE_ALIASES_TO_FULL_NAMES,
        LaravelSetList::LARAVEL_IF_HELPERS,
        FakerSetList::FAKER_10,
    ])
    ->withRules([
        DateWhereClauseToShorthandRector::class,
        RemoveDumpDataDeadCodeRector::class,
        ReverseConditionableMethodCallRector::class,
        WhereNullComparisonToWhereNullRector::class,
    ])
    ->withConfiguredRule(WhereToWhereLikeRector::class, [
        WhereToWhereLikeRector::USING_POSTGRES_DRIVER => false,
    ])
    // Rules that would change conventions the codebase follows consistently:
    // no strict_types declarations, untyped closures, app() instead of resolve(),
    // Carbon instead of the Date facade, scopeName() methods instead of #[Scope],
    // the name of a caught exception as the code chose it.
    // A migration that cannot be undone keeps its empty down() with the reason; a test
    // that searches the Blade source for "\App\Sortable::..." keeps that text; and
    // `php artisan config:cache` writes the configuration out as PHP, which a closure cannot be.
    ->withSkip([
        __DIR__.'/bootstrap/cache',
        RemoveEmptyClassMethodRector::class => [__DIR__.'/database/migrations'],
        StringClassNameToClassConstantRector::class => [__DIR__.'/tests/Feature/SortOnTouchTest.php'],
        UseClassKeywordForClassNameResolutionRector::class => [__DIR__.'/tests/Feature/SortOnTouchTest.php'],
        ArrayToFirstClassCallableRector::class => [__DIR__.'/config'],
        SafeDeclareStrictTypesRector::class,
        AddClosureVoidReturnTypeWhereNoReturnRector::class,
        AddArrowFunctionReturnTypeRector::class,
        AppToResolveRector::class,
        AssertSeeToAssertSeeHtmlRector::class,
        CarbonToDateFacadeRector::class,
        CatchExceptionNameMatchingTypeRector::class,
        ScopeNamedClassMethodToScopeAttributedClassMethodRector::class,
    ])
    ->withImportNames(removeUnusedImports: true);
