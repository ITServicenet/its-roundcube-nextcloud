<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — scelta del tema grafico.
 *
 * Tre fonti: il tema predefinito dell'amministratore (`its_nextcloud.theme`), il blocco della scelta
 * (`its_nextcloud.theme_locked`) e la preferenza dell'utente (`its_theme` nelle sue preferenze).
 * Nessuna dipendenza da Roundcube: riceve valori e restituisce il nome del tema, così si prova senza
 * avviarlo.
 *
 * Un nome sconosciuto non è mai un errore e non arriva mai a un percorso di file: vale come «nessun
 * tema» (per il predefinito) o come «segui il predefinito» (per la scelta dell'utente).
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class Theme
{
    /** Temi che esistono: un file `skins/elastic/theme-<nome>.css` per ciascuno. */
    public const NAMES = ['its365'];

    /**
     * Nomi che i temi hanno avuto prima, ancora validi: prima il tema si chiamava `m365`, e quel valore può stare in
     * configurazioni scritte e nelle preferenze degli utenti che hanno scelto il tema.
     * Si leggono come il nome nuovo; non si scrivono più.
     */
    public const LEGACY = ['m365' => 'its365'];

    /** Scelta dell'utente: «segui il predefinito dell'amministratore» (valore salvato: vuoto). */
    public const FOLLOW_DEFAULT = '';

    /** Scelta dell'utente: nessun tema. */
    public const NONE = 'none';

    /** Nome di un tema che esiste, oppure stringa vuota. */
    public static function normalize($value): string
    {
        $name = strtolower(trim(is_scalar($value) ? (string) $value : ''));
        $name = self::LEGACY[$name] ?? $name;

        return in_array($name, self::NAMES, true) ? $name : '';
    }

    /** Scelta dell'utente: `''` (predefinito), `'none'` o il nome di un tema. Il resto vale predefinito. */
    public static function choice($value): string
    {
        $name = strtolower(trim(is_scalar($value) ? (string) $value : ''));

        if ($name === self::NONE) {
            return self::NONE;
        }

        return self::normalize($name);
    }

    /**
     * Il tema da caricare: nome oppure stringa vuota per nessuno.
     *
     * Con la scelta bloccata decide solo l'amministratore; altrimenti la scelta dell'utente vince sul
     * predefinito, che vale per chi non ha scelto.
     */
    public static function resolve($serverDefault, bool $locked, $choice): string
    {
        $default = self::normalize($serverDefault);

        if ($locked) {
            return $default;
        }

        $choice = self::choice($choice);

        if ($choice === self::NONE) {
            return '';
        }

        return $choice !== self::FOLLOW_DEFAULT ? $choice : $default;
    }
}
