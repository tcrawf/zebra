<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Tcrawf\Zebra\Update\SelfUpdaterInterface;
use Tcrawf\Zebra\Version;

class SelfUpdateCommand extends Command
{
    private readonly string $pharPath;

    /**
     * @param SelfUpdaterInterface $selfUpdater
     * @param string|null $pharPath Path of the PHAR to update, defaults to the running one ('' if there is none)
     */
    public function __construct(
        private readonly SelfUpdaterInterface $selfUpdater,
        ?string $pharPath = null
    ) {
        $this->pharPath = $pharPath ?? \Phar::running(false);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('self-update')
            ->setDescription('Update the installed zebra PHAR to the latest release')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Only check whether a newer version is available');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $currentVersion = Version::getVersion();
        $checkOnly = (bool) $input->getOption('check');

        if (!$checkOnly && $this->pharPath === '') {
            $output->writeln('<error>Only an installed zebra PHAR can update itself.</error>');
            $output->writeln('Update the source instead, then run: ./bin/zebra install');
            return Command::FAILURE;
        }

        try {
            $release = $this->selfUpdater->getLatestRelease();

            if (!$release->isNewerThan($currentVersion)) {
                $output->writeln(sprintf(
                    '<info>zebra %s is up to date</info> (latest release: %s).',
                    $currentVersion,
                    $release->version
                ));
                return Command::SUCCESS;
            }

            $output->writeln(sprintf('zebra %s is available, you have %s.', $release->version, $currentVersion));
            $output->writeln($release->url);

            if ($checkOnly) {
                $output->writeln('Run <info>zebra self-update</info> to install it.');
                return Command::SUCCESS;
            }

            $output->writeln('Downloading...');
            $this->selfUpdater->update($release, $this->pharPath);
        } catch (\RuntimeException $e) {
            $output->writeln('<error>Update failed.</error> ' . OutputFormatter::escape($e->getMessage()));
            return Command::FAILURE;
        }

        // The running PHAR has been replaced: use only classes that are already loaded from here on
        $output->writeln(sprintf('<info>Updated zebra to %s.</info>', $release->version));

        return Command::SUCCESS;
    }
}
