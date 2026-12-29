<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Editor\EditorException;
use Tcrawf\Zebra\Editor\ExternalEditor;

class ConfigCommand extends Command
{
    public function __construct(
        private readonly ConfigFileStorageInterface $configStorage,
        private readonly ExternalEditor $externalEditor = new ExternalEditor()
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('config')
            ->setDescription('Get and set configuration options')
            ->addArgument('key', InputArgument::OPTIONAL, 'Configuration key in format section.option')
            ->addArgument('value', InputArgument::OPTIONAL, 'Value to set')
            ->addOption('edit', 'e', InputOption::VALUE_NONE, 'Edit the configuration file with an editor');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $edit = $input->getOption('edit');
        if ($edit) {
            return $this->editConfig($input, $io);
        }

        $key = $input->getArgument('key');
        $value = $input->getArgument('value');

        if ($key === null) {
            $io->text($this->getSynopsis());
            return Command::SUCCESS;
        }

        if ($value === null) {
            // Get value
            $configValue = $this->configStorage->get($key);
            if ($configValue === null) {
                $io->warning(sprintf("Configuration key '%s' not found.", PlainText::removeControlSequences($key)));
                return Command::SUCCESS;
            }

            if (is_array($configValue)) {
                $json = json_encode($configValue, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                $output->writeln((string) $json, OutputInterface::OUTPUT_RAW);
            } else {
                $io->writeln(PlainText::format((string) $configValue));
            }

            return Command::SUCCESS;
        }

        // Set value
        // Try to parse as JSON first (for arrays/objects), otherwise use as string
        $decodedValue = json_decode($value, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $this->configStorage->set($key, $decodedValue);
        } else {
            $this->configStorage->set($key, $value);
        }

        $io->writeln(sprintf(
            "<info>Configuration key '%s' set to '%s'</info>",
            PlainText::format($key),
            PlainText::format($value)
        ));

        return Command::SUCCESS;
    }

    /**
     * Edit a copy of the configuration in an editor and save it once it is valid.
     */
    private function editConfig(InputInterface $input, SymfonyStyle $io): int
    {
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $originalContent = (string) json_encode((object) $this->configStorage->read(), $flags);
        $content = $originalContent;

        while (true) {
            try {
                $editedContent = $this->externalEditor->edit($content);
            } catch (EditorException $e) {
                $io->error(PlainText::removeControlSequences($e->getMessage()));
                return Command::FAILURE;
            }

            if ($editedContent === $originalContent) {
                $io->info('No changes made.');
                return Command::SUCCESS;
            }

            $config = json_decode($editedContent, true);
            if (is_array($config) && ($config === [] || !array_is_list($config))) {
                $this->configStorage->write($config);
                $io->writeln('<info>Configuration updated successfully.</info>');
                return Command::SUCCESS;
            }

            $io->error(
                json_last_error() === JSON_ERROR_NONE
                    ? 'The configuration must be a JSON object. Nothing was saved.'
                    : sprintf('Invalid JSON: %s. Nothing was saved.', json_last_error_msg())
            );
            // Giving up is the only choice if nobody can answer, or if the editor changes nothing
            if ($editedContent === $content || !$io->confirm('Edit again?', $input->isInteractive())) {
                return Command::FAILURE;
            }
            $content = $editedContent;
        }
    }
}
