<?php

use Escalated\Laravel\Console\Commands\InstallCommand;
use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory as ComponentsFactory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * escalated:install runs migrations only when asked: the prompt defaults to
 * No, a production application needs a second, explicit yes, and a
 * non-interactive run migrates only with --migrate.
 */

/**
 * The install command with $answers typed at its prompts, one per line
 * (an empty line takes the default).
 */
function installCommandAnswering(array $answers = [], array $options = [], bool $interactive = true): InstallCommand
{
    $command = new InstallCommand;
    $command->setLaravel(app());

    $input = new ArrayInput($options, $command->getDefinition());
    $input->setInteractive($interactive);
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, implode(PHP_EOL, $answers).PHP_EOL);
    rewind($stream);
    $input->setStream($stream);

    $output = new OutputStyle($input, new BufferedOutput);
    (new ReflectionProperty($command, 'input'))->setValue($command, $input);
    $command->setOutput($output);
    (new ReflectionProperty($command, 'components'))->setValue($command, app()->make(ComponentsFactory::class, ['output' => $output]));

    return $command;
}

function confirmsMigrations(InstallCommand $command): bool
{
    return (new ReflectionMethod($command, 'confirmRunMigrations'))->invoke($command);
}

afterEach(function () {
    app()->detectEnvironment(fn () => 'testing');
});

it('does not run migrations when the prompt is answered with the default', function () {
    expect(confirmsMigrations(installCommandAnswering([''])))->toBeFalse();
});

it('runs migrations outside production when the prompt is answered yes', function () {
    expect(confirmsMigrations(installCommandAnswering(['yes'])))->toBeTrue();
});

it('asks again in production and defaults to not running migrations', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(confirmsMigrations(installCommandAnswering(['yes', ''])))->toBeFalse()
        ->and(confirmsMigrations(installCommandAnswering(['yes', 'yes'])))->toBeTrue()
        ->and(confirmsMigrations(installCommandAnswering(['no', 'yes'])))->toBeFalse();
});

it('does not run migrations non-interactively unless --migrate is given', function (string $environment) {
    app()->detectEnvironment(fn () => $environment);

    expect(confirmsMigrations(installCommandAnswering(interactive: false)))->toBeFalse()
        ->and(confirmsMigrations(installCommandAnswering(options: ['--migrate' => true], interactive: false)))->toBeTrue();
})->with(['local', 'production']);
