<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Console;

use Hashox\AuditTrail\Contracts\AuditStorage;
use Illuminate\Console\Command;
use Illuminate\Console\View\Components\Factory;

/**
 * right-to-erasure support — `audit-trail:anonymize`
 * per the frozen contract name.
 *
 * @internal Command name + `{user} {--delete}` shape are Public
 * The implementation may change freely.
 *
 * Two modes over one identity scope (`user_id`, optionally narrowed by
 * `--user-type` so equal numeric ids from different user models never merge —
 * the established precedent):
 * - default: anonymize through {@see AuditStorage::anonymizeByUser()} — rows
 * survive, the actor reference is nulled and the cached display fields are
 * replaced by a fixed placeholder ("keep logs but remove user identity").
 * - `--delete`: hard delete through {@see AuditStorage::deleteByUser()}.
 *
 * Both operations are irreversible and run through the bound storage seam, so
 * a custom driver's privacy semantics apply. Unrelated rows (other users,
 * guest/system rows with NULL user_id) are never touched. The command only
 * erases audit-log references — the host application remains responsible for
 * its own user tables and for the wider erasure obligation, documented in
 * docs/retention-and-privacy.md.
 *
 * Only aggregate counts are printed — never names, emails or other identity
 * values (safeguard: no personal data in console output or logs).
 */
class AnonymizeAuditUserCommand extends Command
{
    /**
     * Laravel-populated console view components (must be declared by every
     * custom command subclass using the factory — strict-typing pitfall).
     *
     * @var Factory
     */
    protected $components;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'audit-trail:anonymize
                    {user : Numeric user id whose audit rows are erased}
                    {--user-type= : User model class (or morph alias) stored in user_type; omit only when ids are unique across user models}
                    {--delete : Hard-delete the rows instead of anonymizing them}
                    {--force : Skip the irreversible-erasure confirmation}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Erase a user\'s identity from audit logs — anonymize (default) or delete ';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(AuditStorage $storage): int
    {
        $userId = trim((string) $this->argument('user'));

        if ($userId === '' || ! preg_match('/^\d{1,20}$/', $userId)) {
            $this->components->error('The user argument must be the numeric user id recorded in audit rows.');

            return self::FAILURE;
        }

        $userType = $this->option('user-type');
        $userType = is_string($userType) && trim($userType) !== '' ? trim($userType) : null;
        $delete = (bool) $this->option('delete');
        $mode = $delete ? 'delete' : 'anonymize';
        $scope = $userType !== null ? "{$mode} every audit row of user [{$userId}] ({$userType})" : "{$mode} every audit row of user [{$userId}] across all user types";

        if (! $this->confirmed("This will irreversibly {$scope}. Continue?")) {
            $this->components->warn('Erasure aborted; no rows were changed.');

            return self::SUCCESS;
        }

        $affected = $delete
            ? $storage->deleteByUser($userId, $userType)
            : $storage->anonymizeByUser($userId, $userType);

        $this->components->info(sprintf(
            'Erasure complete: %d audit row(s) %s for user [%s]%s.',
            $affected,
            $delete ? 'deleted' : 'anonymized',
            $userId,
            $userType !== null ? " ({$userType})" : '',
        ));

        if (! $delete) {
            $this->components->twoColumnDetail(
                'Rows kept with identity removed',
                (string) $affected,
            );
        }

        return self::SUCCESS;
    }

    /**
     * Irreversible-action confirmation: `--force` answers yes; an interactive
     * run gets a yes/no prompt; a run that can neither (piped, no TTY, no
     * --force) aborts instead of throwing — an unattended erasure must never
     * run unconfirmed.
     */
    private function confirmed(string $question): bool
    {
        if ((bool) $this->option('force')) {
            return true;
        }

        try {
            return (bool) $this->components->confirm($question, false);
        } catch (\Throwable) {
            return false;
        }
    }
}
