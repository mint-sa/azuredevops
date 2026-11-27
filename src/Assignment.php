<?php

namespace GlpiPlugin\Azuredevops;

use CommonITILActor;
use Ticket_User;
use User;

/**
 * The technicians of the ticket and the person its work items are assigned to, matched by e-mail (1.0.17):
 * - GLPI → Azure DevOps: the work item is assigned to the last technician assigned to the ticket;
 * - Azure DevOps → GLPI: the person assigned in Azure DevOps is added to the technicians of the ticket (the others
 *   stay).
 * What the plugin does itself on one side is never taken for a change made on that side (no ping-pong).
 */
final class Assignment
{
    public static function isEnabled(): bool
    {
        return Settings::get('sync_assignment') === '1';
    }

    /** E-mail of the last technician assigned to the ticket, null = none (or no e-mail). */
    public static function lastTechnicianMail(int $tickets_id): ?string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = $DB->request([
            'SELECT' => ['users_id'],
            'FROM'   => Ticket_User::getTable(),
            'WHERE'  => ['tickets_id' => $tickets_id, 'type' => CommonITILActor::ASSIGN, 'users_id' => ['>', 0]],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current();

        return $row ? self::mailOf((int) $row['users_id']) : null;
    }

    /** E-mail of a GLPI user: its default e-mail, else its login when it is an e-mail (SSO accounts). */
    public static function mailOf(int $users_id): ?string
    {
        $user = new User();
        if (!$user->getFromDB($users_id)) {
            return null;
        }
        foreach ([(string) $user->getDefaultEmail(), (string) $user->fields['name']] as $candidate) {
            $candidate = mb_strtolower(trim($candidate));
            if (str_contains($candidate, '@')) {
                return $candidate;
            }
        }

        return null;
    }

    /** GLPI user with this e-mail (or this login), 0 = none. */
    public static function userIdByMail(string $mail): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $mail = mb_strtolower(trim($mail));
        if ($mail === '') {
            return 0;
        }
        $user = new User();
        if ($user->getFromDBbyEmail($mail, ['glpi_users.is_deleted' => 0])) {
            return (int) $user->getID();
        }
        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => User::getTable(),
            'WHERE'  => ['name' => $mail, 'is_deleted' => 0],
            'LIMIT'  => 1,
        ])->current();

        return $row ? (int) $row['id'] : 0;
    }

    /**
     * Add the user to the technicians of the ticket (written by the plugin: not sent back to Azure DevOps).
     *
     * @return bool true if added, false if already there
     */
    public static function addTechnician(int $tickets_id, int $users_id): bool
    {
        if (countElementsInTable(Ticket_User::getTable(), ['tickets_id' => $tickets_id, 'users_id' => $users_id, 'type' => CommonITILActor::ASSIGN]) > 0) {
            return false;
        }

        return (bool) Outbox::muted(static fn() => (new Ticket_User())->add([
            'tickets_id' => $tickets_id,
            'users_id'   => $users_id,
            'type'       => CommonITILActor::ASSIGN,
        ]));
    }
}
