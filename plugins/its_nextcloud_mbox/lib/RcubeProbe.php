<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Prova di connessione con le librerie di Roundcube: `rcube_imap_generic` per l'IMAP e
 * `Net_SMTP` per l'SMTP, le stesse che userà la webmail per le caselle vere.
 *
 * Gira solo dentro Roundcube (le classi arrivano dal suo caricamento): è coperta dalla prova
 * dal vivo (`tests/live/`), non dai test unitari.
 *
 * Gli avvisi di PHP si RACCOLGONO durante la prova invece di lasciarli al gestore globale:
 * con il TLS implicito, un certificato rifiutato non arriva nell'errore della libreria («Failed
 * to connect socket») ma solo come avviso di PHP. Raccoglierli serve a distinguere un problema
 * di certificato da uno di rete, e evita di riempire il log a ogni prova.
 */
final class RcubeProbe implements Probe
{
    public function imap(array $target, string $user, string $pass, array $tls, int $timeout): array
    {
        $imap = new \rcube_imap_generic();

        [$result, $warnings] = self::capture(static function () use ($imap, $target, $user, $pass, $tls, $timeout): array {
            try {
                $connected = $imap->connect($target['host'], $user, $pass, [
                    'port'           => $target['port'],
                    'ssl_mode'       => $target['scheme'],
                    'timeout'        => $timeout,
                    'socket_options' => $tls,
                ]);

                return ['connected' => (bool) $connected, 'error' => (string) $imap->error, 'exception' => null];
            } catch (\Throwable $e) {
                return ['connected' => false, 'error' => '', 'exception' => $e->getMessage()];
            } finally {
                $imap->closeConnection();
            }
        });

        if ($result['exception'] !== null) {
            return ['ok' => false, 'code' => 'error', 'detail' => Scrub::text($result['exception'], [$pass])];
        }

        if ($result['connected']) {
            return ['ok' => true, 'code' => 'ok', 'detail' => ''];
        }

        $detail = Scrub::text($result['error'], [$pass]);

        return ['ok' => false, 'code' => self::classify($result['error'] . ' ' . implode(' ', $warnings)), 'detail' => $detail];
    }

    public function smtp(array $target, string $user, string $pass, array $tls, int $timeout): array
    {
        [$result, $warnings] = self::capture(static function () use ($target, $user, $pass, $tls, $timeout): array {
            $smtp = null;

            try {
                $host = ($target['scheme'] === 'ssl' ? 'ssl://' : '') . $target['host'];
                $smtp = new \Net_SMTP($host, $target['port'], 'localhost', false, 0, $tls);

                $step = $smtp->connect($timeout);

                if (is_a($step, 'PEAR_Error')) {
                    return ['phase' => 'connect', 'error' => (string) $step->getMessage()];
                }

                if ($target['scheme'] === 'tls') {
                    $step = $smtp->starttls();

                    if (is_a($step, 'PEAR_Error')) {
                        return ['phase' => 'tls', 'error' => (string) $step->getMessage()];
                    }
                }

                // Il canale è già cifrato (implicito, o STARTTLS appena fatto): niente STARTTLS nell'auth.
                $step = $smtp->auth($user, $pass, '', false);

                if (is_a($step, 'PEAR_Error')) {
                    return ['phase' => 'auth', 'error' => (string) $step->getMessage()];
                }

                return ['phase' => 'ok', 'error' => ''];
            } catch (\Throwable $e) {
                return ['phase' => 'exception', 'error' => $e->getMessage()];
            } finally {
                if ($smtp !== null) {
                    @$smtp->disconnect();
                }
            }
        });

        if ($result['phase'] === 'ok') {
            return ['ok' => true, 'code' => 'ok', 'detail' => ''];
        }

        $detail = Scrub::text($result['error'], [$pass]);

        if ($result['phase'] === 'exception') {
            return ['ok' => false, 'code' => 'error', 'detail' => $detail];
        }

        // Nella fase di connessione la causa può essere il certificato: lo dicono gli avvisi.
        $code = $result['phase'];

        if ($code === 'connect' && self::classify($result['error'] . ' ' . implode(' ', $warnings)) === 'tls') {
            $code = 'tls';
        }

        return ['ok' => false, 'code' => $code, 'detail' => $detail];
    }

    /**
     * I filtri: si parla ManageSieve direttamente, senza passare dal plugin `managesieve` (che può
     * non essere attivo e il cui costruttore si collega da solo). Solo collegamento, TLS e accesso
     * con PLAIN, sempre su un canale cifrato (la password non parte mai in chiaro).
     */
    public function sieve(array $target, string $user, string $pass, array $tls, int $timeout): array
    {
        [$result, $warnings] = self::capture(static function () use ($target, $user, $pass, $tls, $timeout): array {
            return self::sieveSession($target, $user, $pass, $tls, $timeout);
        });

        if ($result['phase'] === 'ok') {
            return ['ok' => true, 'code' => 'ok', 'detail' => ''];
        }

        $detail = Scrub::text($result['error'], [$pass]);

        if ($result['phase'] === 'connect' && self::classify($result['error'] . ' ' . implode(' ', $warnings)) === 'tls') {
            return ['ok' => false, 'code' => 'tls', 'detail' => $detail];
        }

        return ['ok' => false, 'code' => $result['phase'] === 'exception' ? 'error' : $result['phase'], 'detail' => $detail];
    }

    /** @return array{phase:string,error:string} fase in cui si è fermata (`ok` se è riuscita) */
    private static function sieveSession(array $target, string $user, string $pass, array $tls, int $timeout): array
    {
        $fp = null;

        try {
            $implicit = $target['scheme'] === 'ssl';
            $host     = strpos($target['host'], ':') !== false ? '[' . $target['host'] . ']' : $target['host'];
            $address  = ($implicit ? 'ssl://' : 'tcp://') . $host . ':' . $target['port'];

            $fp = stream_socket_client($address, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, stream_context_create($tls));

            if ($fp === false) {
                return ['phase' => 'connect', 'error' => $errstr !== '' ? $errstr : 'connessione non riuscita'];
            }

            stream_set_timeout($fp, $timeout);

            $caps = self::sieveRead($fp);
            $head = SieveReply::status($caps);

            if ($head['status'] !== 'OK') {
                return ['phase' => 'error', 'error' => $head['status'] === '' ? 'nessuna risposta dal server' : $head['message']];
            }

            if (!$implicit) {
                if (!SieveReply::offersStartTls($caps)) {
                    return ['phase' => 'tls', 'error' => 'il server non offre STARTTLS'];
                }

                fwrite($fp, "STARTTLS\r\n");

                if (SieveReply::status(self::sieveRead($fp))['status'] !== 'OK') {
                    return ['phase' => 'tls', 'error' => 'STARTTLS rifiutato dal server'];
                }

                if (stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    return ['phase' => 'tls', 'error' => 'negoziazione TLS non riuscita'];
                }

                // Dopo STARTTLS il server ripete le capacità.
                $caps = self::sieveRead($fp);
            }

            if (!SieveReply::offersSasl($caps, 'PLAIN')) {
                return ['phase' => 'error', 'error' => 'il server non offre l\'autenticazione PLAIN'];
            }

            fwrite($fp, SieveReply::authenticatePlain($user, $pass) . "\r\n");
            $auth = SieveReply::status(self::sieveRead($fp));

            if ($auth['status'] === 'OK') {
                fwrite($fp, "LOGOUT\r\n");

                return ['phase' => 'ok', 'error' => ''];
            }

            return ['phase' => $auth['status'] === 'NO' ? 'auth' : 'error', 'error' => $auth['message']];
        } catch (\Throwable $e) {
            return ['phase' => 'exception', 'error' => $e->getMessage()];
        } finally {
            if (is_resource($fp)) {
                fclose($fp);
            }
        }
    }

    /**
     * Legge una risposta ManageSieve intera (fino alla riga OK, NO o BYE), con un tetto di righe
     * e di byte: un server che non finisce mai non deve bloccare la richiesta.
     *
     * @param resource $fp
     */
    private static function sieveRead($fp): string
    {
        $text = '';

        for ($i = 0; $i < 64 && strlen($text) < 16384; $i++) {
            $line = fgets($fp, 4096);

            if ($line === false) {
                break;
            }

            $text .= $line;

            if (SieveReply::isFinal($line)) {
                break;
            }
        }

        return $text;
    }

    /**
     * Esegue $fn raccogliendo gli avvisi di PHP.
     *
     * @return array{0:mixed,1:string[]} il risultato e gli avvisi
     */
    private static function capture(callable $fn): array
    {
        $warnings = [];

        set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        // Roundcube manda ogni errore di PEAR (quindi di Net_SMTP) al proprio log. Una prova
        // che fallisce è un esito normale, da mostrare all'utente, non un errore del server:
        // durante la prova gli errori si restituiscono a chi chiama, poi si rimette il gestore.
        $pear = class_exists('PEAR', false) && defined('PEAR_ERROR_RETURN');

        if ($pear) {
            $mode    = $GLOBALS['_PEAR_default_error_mode'] ?? PEAR_ERROR_RETURN;
            $options = $GLOBALS['_PEAR_default_error_options'] ?? null;
            \PEAR::setErrorHandling(PEAR_ERROR_RETURN);
        }

        try {
            $result = $fn();
        } finally {
            if ($pear) {
                \PEAR::setErrorHandling($mode, $options);
            }

            restore_error_handler();
        }

        return [$result, $warnings];
    }

    /**
     * Distingue la causa dal testo: il certificato o la cifratura, la rete, le credenziali.
     *
     * I criteri sono precisi di proposito: «ssl» da solo compare in ogni indirizzo `ssl://host`
     * e farebbe passare per problema di certificato anche una porta chiusa.
     */
    private static function classify(string $text): string
    {
        if (preg_match('/certificate|crypto|handshake|SSL operation|verify failed|STARTTLS/i', $text)) {
            return 'tls';
        }

        if (preg_match('/refused|timed out|timeout|unreachable|no route|resolve|getaddrinfo|could not connect|failed to connect|not connected/i', $text)) {
            return 'connect';
        }

        // Solo le frasi che dicono davvero che le credenziali sono state rifiutate: «AUTHENTICATE»
        // da solo è il nome del comando, e compare anche quando la risposta non è mai arrivata.
        if (preg_match('/authentication failed|AUTHENTICATIONFAILED|login failed|invalid credentials|credentials? (?:rejected|invalid)|access denied|permission denied|password/i', $text)) {
            return 'auth';
        }

        return 'error';
    }
}
