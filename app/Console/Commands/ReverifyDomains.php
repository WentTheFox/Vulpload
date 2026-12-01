<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Notifications\DomainStoppedWorking;
use App\Services\DomainVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Hourly: probes every verified custom domain again (see DomainVerifier::probe). After enough consecutive failures a
 * domain is flagged misconfigured, which refuses new uploads to it, and its owner gets one e-mail for the outage. A
 * passing probe clears the flag and re-arms the e-mail for the next outage.
 */
class ReverifyDomains extends Command
{
    protected $signature = 'domains:reverify';

    protected $description = 'Probe the verified custom domains again; flag the ones that stopped reaching this instance and tell their owners';

    public function handle(DomainVerifier $verifier): int
    {
        $probed = $flagged = $mails = 0;

        Domain::whereNotNull('verified_at')->orderBy('host')->each(function (Domain $domain) use ($verifier, &$probed, &$flagged, &$mails) {
            try {
                $verifier->probe($domain);
            } catch (\Throwable $e) {
                // A probe that could not even run says nothing about the domain: it counts neither way
                report($e);
                $this->warn("Could not probe {$domain->host}: {$e->getMessage()}");

                return;
            }
            $probed++;

            if (! $domain->isMisconfigured()) {
                return;
            }
            $flagged++;
            $this->warn("{$domain->host} is misconfigured ({$domain->failed_checks} failed probes in a row)");

            // Once per outage: notified_at stays set until a probe passes. It is set only after the mail went out,
            // so a mail that failed is tried again by the next probe instead of being lost.
            if ($domain->notified_at === null) {
                $owners = $domain->owners();
                try {
                    Notification::send($owners, new DomainStoppedWorking($domain));
                } catch (\Throwable $e) {
                    report($e);
                    $this->error("Could not notify the owner of {$domain->host}: {$e->getMessage()}");

                    return;
                }
                if ($owners->isNotEmpty()) {
                    $domain->forceFill(['notified_at' => now()])->save();
                    $mails++;
                }
            }
        });

        $this->info("Probed $probed domain(s): $flagged misconfigured, $mails notification(s) sent.");

        return self::SUCCESS;
    }
}
