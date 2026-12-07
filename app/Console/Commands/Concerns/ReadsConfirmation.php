<?php

declare(strict_types=1);

/**
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */

namespace App\Console\Commands\Concerns;

/**
 * Confirmation prompt that tells a refusal apart from a missing answer.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */
trait ReadsConfirmation
{
    /**
     * Ask a yes/no question before a destructive action.
     *
     * With --no-interaction, or when standard input ends before an answer
     * (the question helper then turns the input non-interactive), the "no"
     * that confirm() returns is a default nobody chose, so it comes back as
     * null rather than false.
     *
     * @param string $question The question shown to the operator
     * @return bool|null True when confirmed, false when refused, null when no answer could be read
     */
    protected function readConfirmation(string $question): ?bool
    {
        $confirmed = $this->input->isInteractive() && $this->confirm($question);

        return $this->input->isInteractive() ? $confirmed : null;
    }
}
