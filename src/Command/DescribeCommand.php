<?php

declare(strict_types=1);

/*
 * This file is part of TYPO3 Surf.
 *
 * For the full copyright and license information, please view the LICENSE.txt
 * file that was distributed with this source code.
 */

namespace TYPO3\Surf\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\Surf\Domain\Model\Application;
use TYPO3\Surf\Domain\Model\FailedDeployment;
use TYPO3\Surf\Domain\Model\Node;
use TYPO3\Surf\Domain\Model\SimpleWorkflow;
use TYPO3\Surf\Domain\Model\Workflow;
use TYPO3\Surf\Integration\FactoryInterface;

class DescribeCommand extends Command
{
    protected InputInterface $input;

    protected OutputInterface $output;

    private FactoryInterface $factory;

    /**
     * @var string
     */
    protected static $defaultName = 'describe';

    public static function getDefaultName(): ?string
    {
        return 'describe';
    }

    public function __construct(FactoryInterface $factory)
    {
        parent::__construct();
        $this->factory = $factory;
    }

    protected function configure(): void
    {
        $this->setDescription('Describes the flow for the given name')
            ->addArgument(
                'deploymentName',
                InputArgument::REQUIRED,
                'The deployment name'
            )
            ->addOption(
                'configurationPath',
                null,
                InputOption::VALUE_OPTIONAL,
                'Path for deployment configuration files'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->input = $input;
        $this->output = $output;
        $configurationPath = $input->getOption('configurationPath');
        $deploymentName = $input->getArgument('deploymentName');
        $deployment = $this->factory->getDeployment((string)$deploymentName, $configurationPath);
        $workflow = $deployment->getWorkflow();

        if (! $deployment instanceof FailedDeployment) {
            $output->writeln('<success>Deployment ' . $deployment->getName() . '</success>');
            $output->writeln('');
            $output->writeln('Workflow: <success>' . $workflow->getName() . '</success>');

            if ($workflow instanceof SimpleWorkflow) {
                $value = $workflow->isEnableRollback() ? 'true' : 'false';
                $output->writeln('    <comment>Rollback enabled:</comment> <info>' . $value . '</info>');
            }

            $output->writeln('');

            $this->printNodes($deployment->getNodes());

            $this->printApplications($deployment->getApplications(), $workflow);
        }

        return Command::SUCCESS;
    }

    /**
     * @param Node[] $nodes
     */
    protected function printNodes(array $nodes): void
    {
        $this->output->writeln('Nodes:' . PHP_EOL);
        foreach ($nodes as $node) {
            $this->output->writeln('  <success>' . $node->getName() . '</success> <info>(' . $node->getHostname() . ')</info>');
            if ($node->getDeploymentPath() !== '') {
                $this->output->writeln('    <comment>Deployment path</comment>: <success>' . $node->getDeploymentPath() . '</success>');
                $this->output->writeln('    <comment>Releases path</comment>: <success>' . $node->getReleasesPath() . '</success>');
                $this->output->writeln('    <comment>Shared path</comment>: <success>' . $node->getSharedPath() . '</success>');
            }
        }
    }

    /**
     * @param Application[] $applications
     */
    protected function printApplications(array $applications, Workflow $workflow): void
    {
        $this->output->writeln(PHP_EOL . 'Applications:' . PHP_EOL);
        foreach ($applications as $application) {
            $this->output->writeln('  <success>' . $application->getName() . ':</success>');
            $this->output->writeln('    <comment>Deployment path</comment>: <success>' . $application->getDeploymentPath() . '</success>');
            $this->output->writeln('    <comment>Options</comment>:');
            foreach ($application->getOptions() as $key => $value) {
                if (is_array($value)) {
                    $this->output->writeln('      ' . $key . ' =>');
                    foreach ($value as $itemKey => $itemValue) {
                        $itemOutput = is_string($itemKey) ? sprintf('%s => %s', $itemKey, $itemValue) : $itemValue;
                        $this->output->writeln(sprintf('        <success>%s</success>', $itemOutput));
                    }
                } else {
                    $printableValue = is_scalar($value) ? $value : gettype($value);
                    $this->output->writeln('      ' . $key . ' => <success>' . $printableValue . '</success>');
                }
            }
            $this->output->writeln('    <comment>Nodes</comment>: <success>' . implode(', ', $application->getNodes()) . '</success>');

            if ($workflow instanceof SimpleWorkflow) {
                $this->output->writeln('    <comment>Detailed workflow</comment>:');
                $this->printStages($application, $workflow->getStages(), $workflow->getTasks());
            }
        }
    }

    /**
     * @param array<string, mixed> $stages
     * @param array<string, mixed> $tasks
     */
    protected function printStages(Application $application, array $stages, array $tasks): void
    {
        foreach ($stages as $stage) {
            $this->output->writeln('      <comment>' . $stage . ':</comment>');
            foreach (['before', 'tasks', 'after'] as $stageStep) {
                $output = '';
                foreach (['_', $application->getName()] as $applicationName) {
                    $label = $applicationName === '_' ? 'for all applications' : 'for application ' . $applicationName;
                    if (isset($tasks['stage'][$applicationName][$stage][$stageStep])) {
                        foreach ($tasks['stage'][$applicationName][$stage][$stageStep] as $task) {
                            $this->printBeforeAfterTasks($tasks, $application->getName(), $task, 'before', $output);
                            $output .= '          <success>' . $task . '</success> <info>(' . $label . ')</info>' . PHP_EOL;
                            $this->printBeforeAfterTasks($tasks, $application->getName(), $task, 'after', $output);
                        }
                    }
                }

                if ($output !== '') {
                    $this->output->writeln('        <info>' . $stageStep . ':</info>');
                }
                $this->output->write($output);
            }
        }
    }

    /**
     * Print all tasks before or after a task, including the tasks before or after those tasks
     *
     * The order is the order of execution, see Workflow::executeTask().
     *
     * @param array<string, mixed> $tasks
     * @param string $output
     * @param string[] $parentTasks
     */
    private function printBeforeAfterTasks(array $tasks, string $applicationName, string $task, string $step, &$output, array $parentTasks = []): void
    {
        $parentTasks[] = $task;
        foreach (['_', $applicationName] as $name) {
            $label = $name === '_' ? 'for all applications' : 'for application ' . $name;
            if (isset($tasks[$step][$name][$task])) {
                // 'Task "' . $beforeTask . '" before "' . $task
                foreach ($tasks[$step][$name][$task] as $beforeAfterTask) {
                    // Tasks can refer to each other in a cycle
                    $isCycle = in_array($beforeAfterTask, $parentTasks, true);
                    if (!$isCycle) {
                        $this->printBeforeAfterTasks($tasks, $applicationName, $beforeAfterTask, 'before', $output, $parentTasks);
                    }
                    $output .= '          <success>Task ' . $beforeAfterTask . ' ' . $step . ' ' . $task . '</success> <info>(' . $label . ')</info>' . PHP_EOL;
                    if (!$isCycle) {
                        $this->printBeforeAfterTasks($tasks, $applicationName, $beforeAfterTask, 'after', $output, $parentTasks);
                    }
                }
            }
        }
    }
}
