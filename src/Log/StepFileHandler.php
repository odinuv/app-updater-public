<?php

declare(strict_types=1);

namespace App\Log;

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Monolog handler routing agent-channel logs to per-step files, opened and closed around each
 * step; records arriving between steps (or before initRun()) are discarded. Every
 * "Shell: run — done" record also gets a compact commands.log entry, giving a cross-step audit
 * trail of every external process and its timing.
 */
final class StepFileHandler extends AbstractProcessingHandler
{
    /** @var resource|null */
    private mixed $stepHandle     = null;
    /** @var resource|null */
    private mixed $pipelineHandle = null;
    /** @var resource|null */
    private mixed $commandsHandle = null;

    private string $logDir      = '';
    private string $currentStep = 'pipeline';

    public function __construct()
    {
        parent::__construct(Level::Debug, bubble: true);

        $this->setFormatter(new LineFormatter(
            format: "[%datetime%] %level_name%: %message% %context%\n",
            dateFormat: 'Y-m-d H:i:s',
            allowInlineLineBreaks: true,
            ignoreEmptyContextAndExtra: true,
        ));
    }

    /** Once at pipeline start: creates the log directory, opens pipeline.log + commands.log. */
    public function initRun(string $logDir): void
    {
        if (!is_dir($logDir)) {
            mkdir($logDir, 0o777, recursive: true);
        }
        $this->logDir = $logDir;

        $this->pipelineHandle = fopen($logDir . '/pipeline.log', 'a') ?: null;
        $this->commandsHandle = fopen($logDir . '/commands.log', 'a') ?: null;
    }

    public function openStep(string $stepName): void
    {
        $this->closeStep();
        $this->currentStep = $stepName;
        if ($this->logDir !== '') {
            $this->stepHandle = fopen($this->logDir . '/' . $stepName . '.log', 'w') ?: null;
        }
    }

    public function closeStep(): void
    {
        if ($this->stepHandle !== null) {
            fclose($this->stepHandle);
            $this->stepHandle = null;
        }
        $this->currentStep = 'pipeline';
    }

    public function getLogDir(): string
    {
        return $this->logDir;
    }


    protected function write(LogRecord $record): void
    {
        $handle = $this->stepHandle ?? $this->pipelineHandle;
        if ($handle !== null) {
            // Typed `mixed`, but our formatter yields a string.
            $formatted = $record->formatted;
            fwrite($handle, is_scalar($formatted) ? (string) $formatted : '');
        }

        if ($this->commandsHandle !== null
            && str_starts_with($record->message, 'Shell: run — done')
        ) {
            $ctx = $record->context;
            $exitCode = $ctx['exit_code'] ?? '?';
            $duration = $ctx['duration_s'] ?? '?';
            $command  = $ctx['command'] ?? '';
            $line = sprintf(
                "[%s] [%-32s] exit=%-3s %ss  %s\n",
                $record->datetime->format('Y-m-d H:i:s'),
                $this->currentStep,
                is_scalar($exitCode) ? $exitCode : '?',
                str_pad(is_scalar($duration) ? (string) $duration : '?', 6),
                is_scalar($command) ? (string) $command : '',
            );
            fwrite($this->commandsHandle, $line);
        }
    }

    public function close(): void
    {
        $this->closeStep();
        if ($this->pipelineHandle !== null) {
            fclose($this->pipelineHandle);
            $this->pipelineHandle = null;
        }
        if ($this->commandsHandle !== null) {
            fclose($this->commandsHandle);
            $this->commandsHandle = null;
        }
        parent::close();
    }
}
