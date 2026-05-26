<?php

namespace Utils;

class Logger {

    private string $logDir;

    public function __construct(?string $logDir = null) {
        $this->logDir = $logDir ?? LOG_PATH;
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0750, true);
        }
    }

    public function debug(string $message, array $context = []): void {
        if (APP_DEBUG) {
            $this->write('DEBUG', $message, $context);
        }
    }

    public function info(string $message, array $context = []): void {
        $this->write('INFO', $message, $context);
    }

    public function warning(string $message, array $context = []): void {
        $this->write('WARNING', $message, $context);
    }

    public function error(string $message, array $context = []): void {
        $this->write('ERROR', $message, $context);
    }

    private function write(string $level, string $message, array $context): void {
        $date = date('Y-m-d');
        $time = date('Y-m-d H:i:s');
        $file = $this->logDir . "/$date.log";

        $ctx = empty($context) ? '' : ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $line = "[$time] [$level] $message$ctx" . PHP_EOL;

        file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }
}