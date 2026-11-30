<?php

declare(strict_types=1);

namespace App\Logging;

use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\SyslogHandler;
use Monolog\Level;
use Monolog\Logger;

/**
 * Construit les loggers de l'application (web, API HelloAsso, cron).
 *
 * Trois sorties, choisies par la variable d'environnement LOG_OUTPUT :
 *  - `file` (défaut) : fichiers tournants dans logs/<APP_ENV>/<nom>.log, pour le dev local ;
 *  - `syslog` : un message syslog JSON par log, que Clever Cloud collecte puis transmet à Datadog
 *    par un drain (le disque y est éphémère, les fichiers ne servent à rien) ;
 *  - `errorlog` : une ligne JSON par log via error_log(). Sous PHP-FPM, Apache regroupe tous les
 *    messages d'une requête sur une seule ligne : Datadog n'en voit alors que le premier.
 */
final class LoggerFactory
{
    public const OUTPUT_FILE = 'file';
    public const OUTPUT_ERRORLOG = 'errorlog';
    public const OUTPUT_SYSLOG = 'syslog';

    /** Facility syslog des logs de l'application (Apache écrit en local7, crond en cron). */
    public const SYSLOG_FACILITY = LOG_LOCAL0;

    public const DEFAULT_SERVICE = 'twitch-widget';

    /**
     * Sous PHP-FPM, le runtime Clever Cloud coupe les messages d'error_log vers 1 Ko (constaté : coupure
     * à ~1 045 caractères, suffixe « ... »). On garde une marge pour que la ligne JSON reste valide.
     */
    public const DEFAULT_MAX_LINE_BYTES = 1000;

    /** En sortie syslog, rien ne coupe à 1 Ko : on borne seulement les lignes démesurées. */
    public const DEFAULT_SYSLOG_MAX_LINE_BYTES = 8000;

    /**
     * @param string                $channel Nom du canal Monolog (champ `logger.name` dans Datadog)
     * @param string                $name    Nom du fichier de log en sortie `file` (sans extension)
     * @param Level|int|string|null $level   Niveau minimal ; à défaut, LOGLEVEL puis DEBUG
     * @param array<string, mixed>|null $server Variables d'environnement ; à défaut, $_SERVER puis getenv()
     */
    public static function create(
        string $channel,
        string $name,
        Level|int|string|null $level = null,
        ?array $server = null,
    ): Logger {
        // $_SERVER d'abord, puis l'environnement du processus (comme CleverCloudEnv)
        $server ??= $_SERVER + getenv();
        $level ??= $server['LOGLEVEL'] ?? Level::Debug;

        $logger = new Logger($channel);
        $output = strtolower((string) ($server['LOG_OUTPUT'] ?? self::OUTPUT_FILE));

        if ($output === self::OUTPUT_SYSLOG) {
            $service = self::nonEmpty($server['DD_SERVICE'] ?? null) ?? self::DEFAULT_SERVICE;
            $handler = new SyslogHandler($service, self::SYSLOG_FACILITY, $level);
            // Pas d'enveloppe Apache : la ligne arrive intacte, accents et guillemets compris
            $handler->setFormatter(self::datadogFormatter(
                $server,
                self::maxLineBytes($server, self::DEFAULT_SYSLOG_MAX_LINE_BYTES),
                self::plain($server, false),
            ));
            $logger->pushHandler($handler);

            return $logger;
        }

        if ($output === self::OUTPUT_ERRORLOG) {
            $handler = new ErrorLogHandler(ErrorLogHandler::OPERATING_SYSTEM, $level);
            $handler->setFormatter(self::datadogFormatter(
                $server,
                // Aucune limite en CLI (cron), où rien ne coupe la sortie
                self::maxLineBytes($server, PHP_SAPI === 'cli' ? null : self::DEFAULT_MAX_LINE_BYTES),
                // Inactif en CLI (cron), où la ligne arrive intacte
                self::plain($server, PHP_SAPI !== 'cli'),
            ));
            $logger->pushHandler($handler);

            return $logger;
        }

        $logDir = dirname(__DIR__, 2) . '/logs/' . ($server['APP_ENV'] ?? 'production');
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }
        $logger->pushHandler(new RotatingFileHandler($logDir . '/' . $name . '.log', 7, $level));

        return $logger;
    }

    /**
     * @param array<string, mixed> $server
     */
    private static function datadogFormatter(array $server, ?int $maxLineBytes, bool $plain): DatadogFormatter
    {
        return new DatadogFormatter(
            service: self::nonEmpty($server['DD_SERVICE'] ?? null) ?? self::DEFAULT_SERVICE,
            env: self::nonEmpty($server['DD_ENV'] ?? null) ?? self::nonEmpty($server['APP_ENV'] ?? null),
            version: self::nonEmpty($server['DD_VERSION'] ?? null) ?? self::nonEmpty($server['APP_VERSION'] ?? null),
            maxLineBytes: $maxLineBytes,
            plain: $plain,
        );
    }

    /**
     * LOG_MAX_LINE force la limite (0 = aucune), sinon $default.
     *
     * @param array<string, mixed> $server
     */
    private static function maxLineBytes(array $server, ?int $default): ?int
    {
        $configured = $server['LOG_MAX_LINE'] ?? null;
        if (is_numeric($configured)) {
            return (int) $configured > 0 ? (int) $configured : null;
        }

        return $default;
    }

    /**
     * LOG_PLAIN (1/0) force le mode « ASCII sans guillemet ni antislash », sinon $default. Il sert sous
     * PHP-FPM en sortie errorlog, où Apache réécrit les messages (antislash doublés, accents en \xHH)
     * et casse l'échappement JSON.
     *
     * @param array<string, mixed> $server
     */
    private static function plain(array $server, bool $default): bool
    {
        $configured = $server['LOG_PLAIN'] ?? null;
        if (is_string($configured) && $configured !== '') {
            return filter_var($configured, FILTER_VALIDATE_BOOLEAN);
        }

        return $default;
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
