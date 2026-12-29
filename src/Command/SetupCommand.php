<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Client\ConnectionCheckInterface;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Config\EnvFile;
use Tcrawf\Zebra\Config\EnvironmentSource;
use Tcrawf\Zebra\Process\ZebraLauncherInterface;

/**
 * Asks for the URL and the token of the Zebra API and saves them in the .env file.
 */
class SetupCommand extends Command
{
    private const string DEFAULT_TIMEZONE = 'Europe/Zurich';

    /**
     * @param ConnectionCheckInterface $connectionCheck
     * @param ZebraLauncherInterface $launcher
     * @param ConfigFileStorageInterface $configStorage
     * @param EnvFile|null $envFile Defaults to the file of the running zebra
     */
    public function __construct(
        private readonly ConnectionCheckInterface $connectionCheck,
        private readonly ZebraLauncherInterface $launcher,
        private readonly ConfigFileStorageInterface $configStorage,
        private readonly ?EnvFile $envFile = null
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        // There is no option for the token: it would end up in the history of the shell
        $this
            ->setName('setup')
            ->setDescription('Set the URL and the token of the Zebra API');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $envFile = $this->envFile ?? EnvFile::ofRunningZebra();
            if (!$input->isInteractive()) {
                $io->error('The setup asks questions, so it needs a terminal.');
                $io->writeln('In scripts, set the environment variables ZEBRA_BASE_URI and ZEBRA_TOKEN,');
                $io->writeln('or put them into ' . PlainText::format($envFile->path));
                return Command::FAILURE;
            }

            $overriding = array_filter(['ZEBRA_BASE_URI', 'ZEBRA_TOKEN'], EnvironmentSource::isExternal(...));
            if ($overriding !== []) {
                $io->warning(sprintf(
                    'Your environment sets %s, which overrides the values that you save here. ' .
                    'Remove it, e.g. from your shell profile.',
                    implode(' and ', $overriding)
                ));
            }

            $settings = $this->askForWorkingSettings($io, $envFile);
            if ($settings === null) {
                $io->writeln('Nothing was saved.');
                return Command::FAILURE;
            }
            $settings += $this->askForTimezone($io, $envFile);

            $envFile->set($settings);
        } catch (ConsoleRuntimeException | \InvalidArgumentException) {
            // End of the input or too many invalid answers
            $io->error('The setup was aborted, nothing was saved.');
            return Command::FAILURE;
        } catch (\RuntimeException $e) {
            $io->error(PlainText::removeControlSequences($e->getMessage()));
            return Command::FAILURE;
        }

        $io->success(sprintf('Saved in %s', PlainText::removeControlSequences($envFile->path)));
        if ($overriding === []) {
            $this->offerNextSteps($io);
        }

        return Command::SUCCESS;
    }

    /**
     * @return array<string, string>|null Null if the user gives up
     */
    private function askForWorkingSettings(SymfonyStyle $io, EnvFile $envFile): ?array
    {
        $url = $envFile->get('ZEBRA_BASE_URI');
        $token = $envFile->get('ZEBRA_TOKEN');

        while (true) {
            $previousUrl = $url;
            $url = $this->askForUrl($io, $previousUrl);
            // A saved token must not be sent to another server
            $token = $this->askForToken($io, $url === $previousUrl ? $token : null);

            $io->writeln('Testing the connection...');
            try {
                $this->connectionCheck->check($url, $token);
                $io->writeln('<info>The connection works.</info>');
                break;
            } catch (\RuntimeException $e) {
                $io->error(PlainText::removeControlSequences($e->getMessage()));
            }

            if (!$io->confirm('Do you want to change the values?')) {
                if (!$io->confirm('Save them anyway?', false)) {
                    return null;
                }
                break;
            }
        }

        return ['ZEBRA_BASE_URI' => $url, 'ZEBRA_TOKEN' => $token];
    }

    private function askForUrl(SymfonyStyle $io, ?string $default): string
    {
        $question = new Question('URL of Zebra, starting with https://', $default);
        $question->setValidator(self::normaliseUrl(...));

        return $io->askQuestion($question);
    }

    private function askForToken(SymfonyStyle $io, ?string $savedToken): string
    {
        $question = new Question(
            $savedToken === null
                ? 'Your API token (it is not shown while you type or paste it)'
                : 'Your API token (it is not shown; press Enter to keep the saved one)'
        );
        $question->setHidden(true);
        // A hidden question does not notice the end of the input, it would be repeated forever
        $question->setMaxAttempts(3);
        $question->setValidator(static function (?string $value) use ($savedToken): string {
            $value = trim((string) $value);
            if ($value === '') {
                return $savedToken ?? throw new \InvalidArgumentException('The token is required.');
            }
            if (preg_match('/^[\x21-\x26\x28-\x7E]+$/D', $value) !== 1) {
                throw new \InvalidArgumentException('The token contains characters that are not allowed.');
            }

            return $value;
        });

        return $io->askQuestion($question);
    }

    /**
     * Without a saved timezone, every command prints a warning.
     *
     * @return array<string, string>
     */
    private function askForTimezone(SymfonyStyle $io, EnvFile $envFile): array
    {
        if (EnvironmentSource::isExternal('TZ') || $envFile->get('TZ') !== null) {
            return [];
        }

        $question = new Question('Your timezone', self::DEFAULT_TIMEZONE);
        $question->setAutocompleterValues(\DateTimeZone::listIdentifiers());
        $question->setValidator(static function (?string $value): string {
            $value = trim((string) $value);
            if (!in_array($value, \DateTimeZone::listIdentifiers(), true)) {
                throw new \InvalidArgumentException('This timezone is unknown. Example: Europe/Zurich');
            }

            return $value;
        });

        return ['TZ' => $io->askQuestion($question)];
    }

    /**
     * The commands run in a new process, because this one still uses the old settings.
     */
    private function offerNextSteps(SymfonyStyle $io): void
    {
        $steps = ['refresh' => 'Load the projects and activities now?'];
        if ($this->configStorage->get('user.id') === null) {
            $steps = ['user --init' => 'Choose your user and default role now?'] + $steps;
        }

        $zebra = \Phar::running(false) ?: (string) realpath($_SERVER['argv'][0] ?? '');
        foreach ($steps as $command => $question) {
            if (!$io->confirm($question)) {
                $io->writeln(sprintf('You can do it later with: <info>zebra %s</info>', $command));
                continue;
            }
            if ($this->launcher->run($zebra, explode(' ', $command)) !== 0) {
                $io->writeln(sprintf('Try it again later with: <info>zebra %s</info>', $command));
            }
        }
    }

    /**
     * Zebra's API paths start at the root of the server, so a pasted link to any page is good enough.
     */
    private static function normaliseUrl(?string $url): string
    {
        $url = trim((string) $url);
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        if ($host === '' || preg_match('/^[a-z0-9.:\[\]-]+$/D', $host) !== 1) {
            throw new \InvalidArgumentException('This is not a URL. Example: https://zebra.example.com');
        }
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $isLocal)) {
            throw new \InvalidArgumentException('The URL must start with https://, so that your token is encrypted.');
        }

        return $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
