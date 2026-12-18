<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — gerarchia delle eccezioni.
 *
 * Un solo file per l'intera gerarchia: sono classi di due righe, e tenerle
 * insieme rende leggibile la mappatura fra codici HTTP ed eccezioni. Il file è
 * richiesto esplicitamente dal bootstrap, non risolto dall'autoloader.
 *
 * Regola di progetto: ogni errore prevedibile ha la sua classe, così il codice
 * chiamante distingue "quota esaurita" da "credenziali sbagliate" senza
 * ispezionare stringhe. Nessun catch generico, nessun errore ingoiato.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

/**
 * Base di tutte le eccezioni del plugin.
 *
 * Estende RuntimeException e non Exception per distinguere a colpo d'occhio i
 * problemi di runtime (Nextcloud non risponde, credenziali scadute) dagli
 * errori di programmazione, che restano TypeError/LogicException e non vanno
 * catturati.
 */
class NcException extends \RuntimeException
{
    /** Chiave di localizzazione del messaggio da mostrare all'utente. */
    protected string $labelKey = 'its_nextcloud.error_generic';

    public function getLabelKey(): string
    {
        return $this->labelKey;
    }
}

/** Configurazione del plugin assente o non valida: è un errore d'installazione. */
class NcConfigException extends NcException
{
    protected string $labelKey = 'its_nextcloud.error_not_configured';
}

/**
 * Credenziali rifiutate o revocate (HTTP 401).
 *
 * Chi la cattura deve invalidare la credenziale salvata e chiedere all'utente di
 * reinserirla: è l'unico errore che richiede un'azione dell'utente.
 */
class NcAuthException extends NcException
{
    protected string $labelKey = 'its_nextcloud.error_auth';
}

/**
 * La credenziale salvata è stata rifiutata da Nextcloud e non si riprova.
 *
 * Dopo un 401 la app-password si TIENE ma si segna come rifiutata: non è detto
 * che sia sbagliata (può esserlo lo username, o il 401 può essere transitorio) e
 * cancellarla faceva perdere all'utente una credenziale valida. Finché non cambia
 * lo username, non la reinserisce o non preme «Verifica connessione», non partono
 * altre richieste con quella coppia: Nextcloud blocca per tentativi falliti.
 *
 * Non è mai partita una richiesta, come per NcCredentialMissingException, ma
 * all'utente va detta un'altra cosa: la credenziale c'è e va ricontrollata.
 */
class NcCredentialRejectedException extends NcAuthException
{
    protected string $labelKey = 'its_nextcloud.error_credential_rejected';
}

/**
 * Nessuna credenziale da inviare: non è mai partita una richiesta.
 *
 * Distinta da NcAuthException perché all'utente va detta una cosa diversa.
 * Riportare "Nextcloud ha rifiutato la credenziale" quando non ne è stata
 * inviata nessuna manda a cercare il problema su Nextcloud — l'app-password, la
 * 2FA — mentre basta salvarne una qui. È già costato una diagnosi sulla VM: nei
 * log di Nextcloud non c'era alcun tentativo di accesso, proprio perché non era
 * partito nulla.
 *
 * Estende NcAuthException di proposito: tutti i punti che gestiscono il 401
 * continuano a funzionare senza modifiche, e chi vuole distinguere la cattura
 * prima.
 */
class NcCredentialMissingException extends NcAuthException
{
    protected string $labelKey = 'its_nextcloud.error_no_credential';
}

/** Permessi insufficienti sull'oggetto richiesto (HTTP 403). */
class NcForbiddenException extends NcException
{
    protected string $labelKey = 'its_nextcloud.error_forbidden';
}

/** Oggetto inesistente (HTTP 404). */
class NcNotFoundException extends NcException
{
    protected string $labelKey = 'its_nextcloud.error_not_found';
}

/**
 * Precondizione fallita (HTTP 412).
 *
 * Su PUT con If-None-Match significa "esiste già"; con If-Match significa
 * "modificato da qualcun altro". In entrambi i casi la reazione corretta è
 * rileggere lo stato e decidere, non riprovare alla cieca.
 */
class NcConflictException extends NcException
{
    protected string $labelKey = 'its_nextcloud.error_conflict';
}

/** Quota Nextcloud esaurita (HTTP 507). */
class NcQuotaException extends NcException
{
    protected string $labelKey = 'its_nextcloud.error_quota';
}

/**
 * Errore di trasporto: DNS, connessione rifiutata, timeout, TLS non valido.
 *
 * Distinta dagli errori HTTP perché non dipende da cosa è stato chiesto: è
 * Nextcloud a non essere raggiungibile.
 */
class NcTransportException extends NcException
{
    protected string $labelKey = 'its_nextcloud.error_unreachable';
}

/**
 * Risposta sintatticamente inattesa: XML malformato, struttura OCS assente.
 *
 * Segnala un disallineamento fra noi e il server, non un errore dell'utente:
 * va loggata con l'id di correlazione.
 */
class NcProtocolException extends NcException
{
    protected string $labelKey = 'its_nextcloud.error_protocol';
}

/**
 * Percorso non valido fornito dal client.
 *
 * Sollevata prima di qualunque chiamata di rete: la traversal si blocca a casa
 * nostra, senza appoggiarsi al fatto che Nextcloud si difenderebbe da sé.
 */
class NcInvalidPathException extends NcException
{
    protected string $labelKey = 'its_nextcloud.error_invalid_path';
}

/**
 * Errore restituito da Nextcloud con un messaggio già localizzato.
 *
 * Tipico delle policy di condivisione ("password obbligatoria", "scadenza
 * massima 7 giorni"). Il messaggio del server è più utile di qualunque nostra
 * riformulazione, quindi va mostrato così com'è.
 */
class NcServerMessageException extends NcException
{
    protected string $labelKey = 'its_nextcloud.error_server_message';

    /** Il messaggio va mostrato tale e quale, non tradotto. */
    public function getServerMessage(): string
    {
        return $this->getMessage();
    }
}
