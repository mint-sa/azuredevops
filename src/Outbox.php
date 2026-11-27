<?php

namespace GlpiPlugin\Azuredevops;

use CommonITILObject;
use CronTask;
use Document;
use Document_Item;
use Dropdown;
use Html;
use ITILFollowup;
use ITILSolution;
use Session;
use Throwable;
use Ticket;
use TicketTask;
use Toolbox;

/**
 * GLPI → Azure DevOps after the creation: what is added to a ticket once its work items exist is sent to them, so the
 * developers, who only work in Azure DevOps, see it.
 *
 * - a followup, a task or a solution becomes a comment of the work item (author, date, private or not, HTML with its
 *   inline images), and the files attached to it are attached to the work item;
 * - a change of the ticket (title, description, priority, category, status...) becomes a summary comment; the fields of
 *   the work item are never overwritten (the developers may have edited them);
 * - a document added to the ticket is attached to the work item.
 *
 * The GLPI hooks only queue the changes (one row per open work item of the ticket): nothing is sent while the
 * technician saves, so Azure DevOps being slow or down never blocks GLPI. The automatic action "PushToWorkItems"
 * (every minute) sends them in order and retries the failures with a growing delay.
 *
 * What the plugin itself writes on the ticket (traces of creation, closure followups, solution) is not sent back.
 */
final class Outbox
{
    public const TABLE      = 'glpi_plugin_azuredevops_outbox';
    public const DOCS_TABLE = 'glpi_plugin_azuredevops_documents';
    /** Comments the plugin wrote in Azure DevOps: never brought back to GLPI. */
    public const COMMENTS_TABLE = 'glpi_plugin_azuredevops_comments';

    public const KIND_FOLLOWUP = 'followup';
    public const KIND_TASK     = 'task';
    public const KIND_SOLUTION = 'solution';
    public const KIND_TICKET   = 'ticket';
    public const KIND_DOCUMENT = 'document';
    public const KIND_PRIORITY = 'priority';
    public const KIND_STATUS   = 'status';
    public const KIND_ASSIGN   = 'assign';

    /** Timeline items sent as comments: kind => GLPI class. */
    private const TIMELINE = [
        self::KIND_FOLLOWUP => ITILFollowup::class,
        self::KIND_TASK     => TicketTask::class,
        self::KIND_SOLUTION => ITILSolution::class,
    ];

    public const STATE_PENDING = 'pending';
    public const STATE_SENT    = 'sent';
    public const STATE_SKIPPED = 'skipped';  // nothing to send any more (followup deleted, work item no longer followed...)
    public const STATE_FAILED  = 'failed';   // given up after MAX_ATTEMPTS

    public const DEFAULT_BATCH_SIZE = 100;

    private const MAX_ATTEMPTS = 8;
    private const MAX_COMMENT_CHARS = 900000;

    /** Ticket fields whose change is reported. */
    private const WATCHED_FIELDS = ['name', 'content', 'status', 'priority', 'urgency', 'impact', 'itilcategories_id', 'time_to_resolve'];

    /** Rows sent / skipped / failed are kept this long (days) for the record. */
    private const KEEP_DAYS = 30;

    private static int $muted = 0;

    // --------------------------------------------------------------- muting

    /**
     * Run $fn without queuing anything: for what the plugin itself writes on tickets.
     *
     * @template T
     * @param callable(): T $fn
     *
     * @return T
     */
    public static function muted(callable $fn): mixed
    {
        self::$muted++;
        try {
            return $fn();
        } finally {
            self::$muted--;
        }
    }

    public static function isMuted(): bool
    {
        return self::$muted > 0;
    }

    // ---------------------------------------------------------------- hooks

    /** item_add hook of ITILFollowup. */
    public static function onFollowupAdd(ITILFollowup $followup): void
    {
        if (($followup->fields['itemtype'] ?? '') === 'Ticket') {
            self::enqueueTimeline((int) $followup->fields['items_id'], self::KIND_FOLLOWUP, (int) $followup->getID());
        }
    }

    /** item_add / item_purge hook of Ticket_User: a technician added to or removed from the ticket. */
    public static function onTechnicianChange(\Ticket_User $actor): void
    {
        if (self::isMuted() || !Assignment::isEnabled() || (int) ($actor->fields['type'] ?? 0) !== \CommonITILActor::ASSIGN || (int) ($actor->fields['users_id'] ?? 0) <= 0) {
            return;
        }
        self::enqueue((int) $actor->fields['tickets_id'], self::KIND_ASSIGN, 0);
    }

    /** item_add hook of TicketTask. */
    public static function onTaskAdd(TicketTask $task): void
    {
        self::enqueueTimeline((int) ($task->fields['tickets_id'] ?? 0), self::KIND_TASK, (int) $task->getID());
    }

    /** item_add hook of ITILSolution. */
    public static function onSolutionAdd(ITILSolution $solution): void
    {
        if (($solution->fields['itemtype'] ?? '') === 'Ticket') {
            self::enqueueTimeline((int) $solution->fields['items_id'], self::KIND_SOLUTION, (int) $solution->getID());
        }
    }

    private static function enqueueTimeline(int $tickets_id, string $kind, int $items_id): void
    {
        if (!self::isMuted() && Settings::get('push_followups') === '1') {
            self::enqueue($tickets_id, $kind, $items_id);
        }
    }

    /** item_add hook of Document_Item: a document added to the ticket itself (Documents tab, timeline). */
    public static function onDocumentItemAdd(Document_Item $document_item): void
    {
        if (self::isMuted() || Settings::get('push_documents') !== '1' || ($document_item->fields['itemtype'] ?? '') !== 'Ticket') {
            return;
        }
        // Images pasted in the description: sent inline with the description change, not as separate files.
        if ((int) ($document_item->fields['timeline_position'] ?? 0) === CommonITILObject::NO_TIMELINE) {
            return;
        }
        // The files of a followup, task or solution are linked to it and sent with it (see sendTimelineItem()).
        self::enqueue((int) $document_item->fields['items_id'], self::KIND_DOCUMENT, (int) $document_item->fields['documents_id']);
    }

    /** item_update hook of Ticket. */
    public static function onTicketUpdate(Ticket $ticket): void
    {
        if (self::isMuted()) {
            return;
        }
        $changed = array_values(array_intersect(self::WATCHED_FIELDS, (array) ($ticket->updates ?? [])));
        if ($changed === []) {
            return;
        }

        // The priority field of the work items follows the priority of the ticket (table of their project, read
        // when sending). Queued whatever the switches of the comments: it is a setting of the project.
        if (in_array('priority', $changed, true) && (int) ($ticket->oldvalues['priority'] ?? 0) !== (int) $ticket->fields['priority']) {
            self::enqueue($ticket->getID(), self::KIND_PRIORITY, (int) $ticket->fields['priority']);
        }
        // The state of the work items follows the status a technician gives to the ticket (second table of their
        // project). The statuses the plugin gives itself are muted above: no ping-pong.
        if (in_array('status', $changed, true) && (int) ($ticket->oldvalues['status'] ?? 0) !== (int) $ticket->fields['status']) {
            self::enqueue($ticket->getID(), self::KIND_STATUS, (int) $ticket->fields['status']);
        }
        if (Settings::get('push_ticket_changes') !== '1') {
            return;
        }

        $changes = [];
        foreach ($changed as $field) {
            $old = $ticket->oldvalues[$field] ?? null;
            $new = $ticket->fields[$field] ?? null;
            if ((string) $old === (string) $new) {
                continue;
            }
            // The description is read again when sending (its inline images are converted then): only flag it here.
            $changes[$field] = $field === 'content' ? ['old' => null, 'new' => null] : ['old' => $old, 'new' => $new];
        }
        if ($changes !== []) {
            self::enqueue($ticket->getID(), self::KIND_TICKET, 0, $changes);
        }
    }

    /** item_purge hook of Ticket. */
    public static function cleanForTicket(Ticket $ticket): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $links = array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => Link::getTable(), 'WHERE' => ['tickets_id' => $ticket->getID()]])), 'id');
        $DB->delete(self::TABLE, ['tickets_id' => $ticket->getID()]);
        if ($links !== []) {
            $DB->delete(self::DOCS_TABLE, ['links_id' => $links]);
            $DB->delete(self::COMMENTS_TABLE, ['links_id' => $links]);
        }
    }

    /**
     * Queue a change for every work item of the ticket that is still followed.
     *
     * @param array<string, mixed>|null $payload
     */
    private static function enqueue(int $tickets_id, string $kind, int $items_id, ?array $payload = null): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($tickets_id <= 0) {
            return;
        }

        try {
            $links = $DB->request([
                'SELECT' => ['id', 'projects_id'],
                'FROM'   => Link::getTable(),
                'WHERE'  => ['tickets_id' => $tickets_id, 'state' => Link::STATE_OPENED],
            ]);
            $now   = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
            $user  = (int) Session::getLoginUserID();
            $projects = in_array($kind, [self::KIND_PRIORITY, self::KIND_STATUS], true) ? Project::all() : [];
            foreach ($links as $link) {
                // The priority / the status are only queued for the work items of a project that follows them.
                if ($kind === self::KIND_PRIORITY && trim((string) ($projects[(int) $link['projects_id']]['priority_field'] ?? '')) === '') {
                    continue;
                }
                if ($kind === self::KIND_STATUS && Project::stateForStatus($projects[(int) $link['projects_id']] ?? [], $items_id) === null) {
                    continue;
                }
                if ($kind === self::KIND_DOCUMENT && self::documentKnown((int) $link['id'], $items_id)) {
                    continue; // already queued or already in Azure DevOps (attached at the creation, for instance)
                }
                $DB->insert(self::TABLE, [
                    'tickets_id'    => $tickets_id,
                    'links_id'      => (int) $link['id'],
                    'kind'          => $kind,
                    'items_id'      => $items_id,
                    'payload'       => $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
                    'users_id'      => $user,
                    'state'         => self::STATE_PENDING,
                    'attempts'      => 0,
                    'date_creation' => $now,
                ]);
            }
        } catch (Throwable $e) {
            // Never break the save of the ticket because of the synchronisation.
            Toolbox::logInFile('azuredevops', sprintf("Could not queue %s #%d of ticket %d: %s\n", $kind, $items_id, $tickets_id, $e->getMessage()));
        }
    }

    private static function documentKnown(int $links_id, int $documents_id): bool
    {
        return countElementsInTable(self::DOCS_TABLE, ['links_id' => $links_id, 'documents_id' => $documents_id]) > 0
            || countElementsInTable(self::TABLE, ['links_id' => $links_id, 'kind' => self::KIND_DOCUMENT, 'items_id' => $documents_id]) > 0;
    }

    // ------------------------------------------------------------- the cron

    public static function cronInfo(string $name): array
    {
        return match ($name) {
            'PushToWorkItems' => [
                'description' => __('Send to Azure DevOps what is added to the tickets (followups, changes, documents)', 'azuredevops'),
                'parameter'   => __('Maximum number of changes sent per run', 'azuredevops'),
            ],
            default => [],
        };
    }

    public static function cronPushToWorkItems(CronTask $task): int
    {
        $limit = (int) ($task->fields['param'] ?? 0);
        $stats = self::run($limit > 0 ? $limit : self::DEFAULT_BATCH_SIZE, $task);

        $task->addVolume($stats['sent']);
        $task->log(sprintf('sent=%d skipped=%d retried=%d failed=%d', $stats['sent'], $stats['skipped'], $stats['retried'], $stats['failed']));

        return $stats['sent'] + $stats['skipped'] > 0 ? 1 : 0;
    }

    /**
     * Send the pending changes, oldest first. For a given work item they are sent in order: when one fails, the next
     * ones of the same work item wait for the next run.
     *
     * @return array{sent: int, skipped: int, retried: int, failed: int}
     */
    public static function run(int $limit = self::DEFAULT_BATCH_SIZE, ?CronTask $task = null): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $stats = ['sent' => 0, 'skipped' => 0, 'retried' => 0, 'failed' => 0];
        $now   = date('Y-m-d H:i:s');

        $rows = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => [
                'state' => self::STATE_PENDING,
                'OR'    => [['date_next_try' => null], ['date_next_try' => ['<=', $now]]],
            ],
            'ORDER' => ['id ASC'],
            'LIMIT' => max(1, $limit),
        ]);

        $projects        = Project::all();
        $clients         = [];
        $blocked_links   = [];
        $blocked_project = [];

        foreach ($rows as $row) {
            $links_id = (int) $row['links_id'];
            if (isset($blocked_links[$links_id])) {
                continue;
            }

            $link = $DB->request(['FROM' => Link::getTable(), 'WHERE' => ['id' => $links_id]])->current();
            if (!$link || $link['state'] !== Link::STATE_OPENED) {
                self::finish($row, self::STATE_SKIPPED, __('The work item is no longer followed.', 'azuredevops'));
                $stats['skipped']++;
                continue;
            }
            $projects_id = (int) $link['projects_id'];
            $project     = $projects[$projects_id] ?? null;
            if ($project === null || empty($project['is_active']) || isset($blocked_project[$projects_id])) {
                continue; // deactivated project: kept for later
            }

            try {
                $clients[$projects_id] ??= Project::client($project);
                $sent = self::send($row, $link, $clients[$projects_id], $project);
                self::finish($row, $sent ? self::STATE_SENT : self::STATE_SKIPPED, null);
                $stats[$sent ? 'sent' : 'skipped']++;
            } catch (AdoException $e) {
                if (in_array($row['kind'], [self::KIND_PRIORITY, self::KIND_STATUS, self::KIND_ASSIGN], true) && !$e->isGlobal() && $e->getKind() !== AdoException::RATE_LIMIT) {
                    // Azure DevOps refuses the value or the field (setting of the project): retrying would not help,
                    // and the comments of the work item must not wait for it.
                    self::finish($row, self::STATE_FAILED, $e->getMessage());
                    $stats['failed']++;
                    self::log($task, sprintf('[%s] %s of work item %d: %s', $project['name'], $row['kind'], $link['workitem_id'], $e->getMessage()));
                    continue;
                }
                $blocked_links[$links_id] = true;
                if ($e->isGlobal()) {
                    // Token refused, Azure DevOps unreachable...: the whole project waits for the next run.
                    $blocked_project[$projects_id] = true;
                }
                $stats[self::retryLater($row, $e->getMessage()) ? 'retried' : 'failed']++;
                self::log($task, sprintf('[%s] %s #%d of ticket %d: %s', $project['name'], $row['kind'], $row['items_id'], $row['tickets_id'], $e->getMessage()));
                if ($e->getKind() === AdoException::RATE_LIMIT) {
                    break;
                }
            } catch (Throwable $e) {
                $blocked_links[$links_id] = true;
                $stats[self::retryLater($row, $e->getMessage()) ? 'retried' : 'failed']++;
                self::log($task, sprintf('%s #%d of ticket %d: %s', $row['kind'], $row['items_id'], $row['tickets_id'], $e->getMessage()));
            }
        }

        // Housekeeping: what is done is kept a while for the record, then forgotten.
        $DB->delete(self::TABLE, [
            'state'         => [self::STATE_SENT, self::STATE_SKIPPED, self::STATE_FAILED],
            'date_creation' => ['<', date('Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_TIMESTAMP)],
        ]);

        return $stats;
    }

    /**
     * Counters of the queue, for the configuration page.
     *
     * @return array{pending: int, failed: int, sent: int}
     */
    public static function counters(): array
    {
        return [
            'pending' => countElementsInTable(self::TABLE, ['state' => self::STATE_PENDING]),
            'failed'  => countElementsInTable(self::TABLE, ['state' => self::STATE_FAILED]),
            'sent'    => countElementsInTable(self::TABLE, ['state' => self::STATE_SENT]),
        ];
    }

    /**
     * @return bool true if something was sent, false if there was nothing (left) to send
     */
    private static function send(array $row, array $link, AdoClient $client, array $project): bool
    {
        $payload = $row['payload'] !== null ? (array) json_decode((string) $row['payload'], true) : [];

        return match ($row['kind']) {
            self::KIND_FOLLOWUP, self::KIND_TASK, self::KIND_SOLUTION => self::sendTimelineItem($row, $link, $client),
            self::KIND_TICKET   => self::sendTicketChanges($row, $link, $client, $payload),
            self::KIND_DOCUMENT => self::sendDocument($row, $link, $client),
            self::KIND_PRIORITY => self::sendPriority($row, $link, $client, $project),
            self::KIND_STATUS   => self::sendStatus($row, $link, $client, $project),
            self::KIND_ASSIGN   => self::sendAssignment($row, $link, $client, $project),
            default             => false,
        };
    }

    // -------------------------------------------------------------- senders

    /**
     * A followup, a task or a solution of the ticket as a comment of the work item.
     */
    private static function sendTimelineItem(array $row, array $link, AdoClient $client): bool
    {
        $class = self::TIMELINE[$row['kind']];
        /** @var ITILFollowup|TicketTask|ITILSolution $item */
        $item = new $class();
        if (!$item->getFromDB((int) $row['items_id'])) {
            return false; // deleted meanwhile
        }
        $fields = $item->fields;

        // Files attached to it (not the images of its text): attached to the work item, listed in the comment.
        $files = [];
        if (Settings::get('push_documents') === '1') {
            $files = self::attachDocuments($link, $client, self::timelineDocuments($class, $item->getID()));
        }

        $author  = (int) ($fields['users_id'] ?? 0) > 0 ? ProjectAccess::userName((int) $fields['users_id']) : '';
        $when    = (string) Html::convDateTime((string) ($fields['date'] ?? $fields['date_creation'] ?? $row['date_creation']));
        $formats = [
            self::KIND_FOLLOWUP => [__('Followup added in GLPI by %1$s on %2$s', 'azuredevops'), __('Followup added in GLPI on %s', 'azuredevops')],
            self::KIND_TASK     => [__('Task added in GLPI by %1$s on %2$s', 'azuredevops'), __('Task added in GLPI on %s', 'azuredevops')],
            self::KIND_SOLUTION => [__('Solution added in GLPI by %1$s on %2$s', 'azuredevops'), __('Solution added in GLPI on %s', 'azuredevops')],
        ][$row['kind']];
        $intro = $author !== ''
            ? sprintf($formats[0], self::esc($author), self::esc($when))
            : sprintf($formats[1], self::esc($when));
        if (!empty($fields['is_private'])) {
            $intro .= ' – <b>' . self::esc(__('private', 'azuredevops')) . '</b>';
        }

        $extra = '';
        if ($row['kind'] === self::KIND_TASK) {
            $details = [];
            if (isset($fields['state'])) {
                $details[] = (string) \Planning::getState((int) $fields['state']);
            }
            if ((int) ($fields['actiontime'] ?? 0) > 0) {
                $details[] = trim(html_entity_decode(strip_tags((string) Html::timestampToString((int) $fields['actiontime'], false)), ENT_QUOTES | ENT_HTML5));
            }
            $details = array_filter($details, static fn(string $d): bool => trim($d) !== '');
            if ($details !== []) {
                $extra = '<p><i>' . self::esc(implode(' – ', $details)) . '</i></p>';
            }
        }

        $html = '<p><i>' . $intro . ' (' . self::ticketLink((int) $row['tickets_id']) . ')</i></p>'
            . $extra
            . self::content((string) ($fields['content'] ?? ''), $link, $client)
            . self::filesList($files);

        self::comment($link, $client, self::limit($html));

        return true;
    }

    /**
     * @param array<string, array{old: mixed, new: mixed}> $changes
     */
    private static function sendTicketChanges(array $row, array $link, AdoClient $client, array $changes): bool
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) $row['tickets_id'])) {
            return false;
        }

        $items = [];
        $description = '';
        foreach ($changes as $field => $change) {
            if ($field === 'content') {
                $description = self::content((string) $ticket->fields['content'], $link, $client);
                continue;
            }
            $label = self::fieldLabel($field);
            $old   = self::fieldValue($field, $change['old'] ?? null);
            $new   = self::fieldValue($field, $change['new'] ?? null);
            $items[] = '<li><b>' . self::esc($label) . '</b> : ' . self::esc($old !== '' ? $old : '–') . ' → ' . self::esc($new !== '' ? $new : '–') . '</li>';
        }
        if ($items === [] && $description === '') {
            return false;
        }

        $author = (int) $row['users_id'] > 0 ? ProjectAccess::userName((int) $row['users_id']) : '';
        $when   = Html::convDateTime((string) $row['date_creation']);
        $intro  = $author !== ''
            ? sprintf(__('Ticket %1$s changed in GLPI by %2$s on %3$s', 'azuredevops'), self::ticketLink($ticket->getID()), self::esc($author), self::esc((string) $when))
            : sprintf(__('Ticket %1$s changed in GLPI on %2$s', 'azuredevops'), self::ticketLink($ticket->getID()), self::esc((string) $when));

        $html = '<p><i>' . $intro . '</i></p>';
        if ($items !== []) {
            $html .= '<ul>' . implode('', $items) . '</ul>';
        }
        if ($description !== '') {
            $html .= '<p><b>' . self::esc(__('New description of the ticket:', 'azuredevops')) . '</b></p><blockquote>' . $description . '</blockquote>';
        }

        self::comment($link, $client, self::limit($html));

        return true;
    }

    /** The priority field of the work item gets the value of the current priority of the ticket. */
    private static function sendPriority(array $row, array $link, AdoClient $client, array $project): bool
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) $row['tickets_id'])) {
            return false;
        }
        if (Project::isFollowupOnlyType($project, (string) $link['workitem_type'])) {
            return false; // an Epic groups many tickets: it has no priority of its own to follow
        }
        $priority = Project::priorityValue($project, (int) $ticket->fields['priority']);
        if ($priority === null) {
            return false; // the project does not follow the priority (or no value for this one)
        }
        $client->updateFields((int) $link['workitem_id'], [$priority[0] => $priority[1]]);

        return true;
    }

    /**
     * The work item takes the state that the table of its project gives to the current status of the ticket, unless
     * its state already stands for that status (05, 06, 07... all mean "Processing (planned)": a technician setting
     * that status must not pull the work item back to 05), or the work is over in Azure DevOps.
     */
    private static function sendStatus(array $row, array $link, AdoClient $client, array $project): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) $row['tickets_id']) || Project::isFollowupOnlyType($project, (string) $link['workitem_type'])) {
            return false;
        }
        $status = (int) $ticket->fields['status'];
        $target = Project::stateForStatus($project, $status);
        if ($target === null) {
            return false; // changed again meanwhile, to a status that moves nothing
        }

        $item    = $client->getWorkItem((int) $link['workitem_id']);
        $current = (string) $item['state'];
        if (strcasecmp($current, $target) === 0 || Project::mappedStatus($project, $current) === $status) {
            return false;
        }
        $category = Project::stateCategory($project, (string) $item['type'], $current);
        if (in_array($category, [Project::CAT_COMPLETED, Project::CAT_REMOVED], true) || Project::mappedStatus($project, $current) === Ticket::SOLVED) {
            return false; // the end of the work is decided in Azure DevOps
        }

        $client->updateFields((int) $link['workitem_id'], ['System.State' => $target]);
        // Known as the current state: the next check does not take it for a change made in Azure DevOps.
        $DB->update(Link::getTable(), ['ado_state' => mb_substr($target, 0, 128)], ['id' => (int) $link['id']]);

        return true;
    }

    /**
     * The work item is assigned to the last technician of the ticket (by e-mail). Nothing when the ticket has no
     * technician with an e-mail any more (the work item keeps its assignee), nor when it is already the one.
     */
    private static function sendAssignment(array $row, array $link, AdoClient $client, array $project): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!Assignment::isEnabled() || Project::isFollowupOnlyType($project, (string) $link['workitem_type'])) {
            return false;
        }
        $mail = Assignment::lastTechnicianMail((int) $row['tickets_id']);
        if ($mail === null) {
            return false;
        }
        $item = $client->getWorkItem((int) $link['workitem_id']);
        if (strcasecmp((string) $item['assigned_to'], $mail) !== 0) {
            $client->updateFields((int) $link['workitem_id'], ['System.AssignedTo' => $mail]);
        }
        // Known as the current assignee: the next check does not take it for a change made in Azure DevOps.
        $DB->update(Link::getTable(), ['ado_assigned' => $mail], ['id' => (int) $link['id']]);

        return strcasecmp((string) $item['assigned_to'], $mail) !== 0;
    }

    private static function sendDocument(array $row, array $link, AdoClient $client): bool
    {
        $files = self::attachDocuments($link, $client, [(int) $row['items_id']]);
        if ($files === []) {
            return false;
        }

        $author = (int) $row['users_id'] > 0 ? ProjectAccess::userName((int) $row['users_id']) : '';
        $intro  = $author !== ''
            ? sprintf(__('Document added to ticket %1$s in GLPI by %2$s', 'azuredevops'), self::ticketLink((int) $row['tickets_id']), self::esc($author))
            : sprintf(__('Document added to ticket %s in GLPI', 'azuredevops'), self::ticketLink((int) $row['tickets_id']));
        self::comment($link, $client, '<p><i>' . $intro . '</i></p>' . self::filesList($files));

        return true;
    }

    /** Post a comment and remember it, so that it is not brought back to GLPI as a followup. */
    private static function comment(array $link, AdoClient $client, string $html): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $id = $client->addComment((int) $link['workitem_id'], $html);
        $DB->insert(self::COMMENTS_TABLE, ['links_id' => (int) $link['id'], 'comment_id' => $id, 'date_creation' => date('Y-m-d H:i:s')]);
    }

    public static function isOwnComment(int $links_id, int $comment_id): bool
    {
        return countElementsInTable(self::COMMENTS_TABLE, ['links_id' => $links_id, 'comment_id' => $comment_id]) > 0;
    }

    // ------------------------------------------------------------ documents

    /**
     * Documents attached to a followup, a task or a solution, except the images shown in its text.
     *
     * @return int[]
     */
    private static function timelineDocuments(string $itemtype, int $items_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = [];
        foreach ($DB->request([
            'SELECT' => ['documents_id', 'timeline_position'],
            'FROM'   => Document_Item::getTable(),
            'WHERE'  => ['itemtype' => $itemtype, 'items_id' => $items_id],
            'ORDER'  => ['id ASC'],
        ]) as $row) {
            if ((int) $row['timeline_position'] !== CommonITILObject::NO_TIMELINE) {
                $ids[] = (int) $row['documents_id'];
            }
        }

        return $ids;
    }

    /**
     * Upload the documents (once per work item) and attach them to the work item.
     *
     * @param int[] $documents_ids
     *
     * @return array<int, array{name: string, url: string|null, note: string|null}> what to list in the comment
     */
    private static function attachDocuments(array $link, AdoClient $client, array $documents_ids): array
    {
        $files     = [];
        $relations = [];
        $attached  = [];
        foreach ($documents_ids as $documents_id) {
            $doc = self::uploaded($link, $client, $documents_id);
            if ($doc === null) {
                continue;
            }
            if ($doc['url'] !== null && !$doc['is_attached']) {
                $relations[] = ['rel' => 'AttachedFile', 'url' => $doc['url'], 'attributes' => ['comment' => $doc['name']]];
                $attached[]  = $documents_id;
            }
            $files[] = ['name' => $doc['name'], 'url' => $doc['url'], 'note' => $doc['note']];
        }

        if ($relations !== []) {
            $client->addRelations((int) $link['workitem_id'], $relations);
            /** @var \DBmysql $DB */
            global $DB;
            $DB->update(self::DOCS_TABLE, ['is_attached' => 1], ['links_id' => (int) $link['id'], 'documents_id' => $attached]);
        }

        return $files;
    }

    /**
     * The copy of a GLPI document in Azure DevOps, uploaded on first use (an attachment can be shown inline and
     * attached: it is uploaded once).
     *
     * @return array{name: string, url: string|null, is_attached: bool, note: string|null}|null null = no such document
     */
    private static function uploaded(array $link, AdoClient $client, int $documents_id): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $document = new Document();
        if (!$document->getFromDB($documents_id)) {
            return null;
        }
        $name = (string) ($document->fields['filename'] ?: $document->fields['name'] ?: ('#' . $documents_id));

        $known = $DB->request(['FROM' => self::DOCS_TABLE, 'WHERE' => ['links_id' => (int) $link['id'], 'documents_id' => $documents_id]])->current();
        if ($known) {
            return ['name' => $name, 'url' => (string) $known['ado_url'], 'is_attached' => (bool) $known['is_attached'], 'note' => null];
        }

        // Link-only document, missing or too big file: named in the comment, not copied.
        $path   = !empty($document->fields['filepath']) ? GLPI_DOC_DIR . '/' . $document->fields['filepath'] : '';
        $max_mb = max(1, (int) Settings::get('max_attachment_mb'));
        if ($path === '' || !is_readable($path)) {
            return ['name' => $name, 'url' => null, 'is_attached' => false, 'note' => __('not copied: file not available', 'azuredevops')];
        }
        if (filesize($path) > $max_mb * 1024 * 1024) {
            return ['name' => $name, 'url' => null, 'is_attached' => false, 'note' => sprintf(__('not copied: larger than %d MB', 'azuredevops'), $max_mb)];
        }

        $res = $client->uploadAttachment($path, $name);
        $DB->insert(self::DOCS_TABLE, [
            'links_id'      => (int) $link['id'],
            'documents_id'  => $documents_id,
            'ado_url'       => mb_substr($res['url'], 0, 1024),
            'is_attached'   => 0,
            'date_creation' => date('Y-m-d H:i:s'),
        ]);

        return ['name' => $name, 'url' => $res['url'], 'is_attached' => false, 'note' => null];
    }

    /**
     * @param array<int, array{name: string, url: string|null, note: string|null}> $files
     */
    private static function filesList(array $files): string
    {
        if ($files === []) {
            return '';
        }
        $items = '';
        foreach ($files as $file) {
            $name   = self::esc($file['name']);
            $items .= '<li>' . ($file['url'] !== null ? '<a href="' . self::esc($file['url']) . '">' . $name . '</a>' : $name)
                . ($file['note'] !== null ? ' <i>(' . self::esc($file['note']) . ')</i>' : '') . '</li>';
        }

        return '<p><b>' . self::esc(__('Attachments:', 'azuredevops')) . '</b></p><ul>' . $items . '</ul>';
    }

    // ---------------------------------------------------------------- texts

    /** GLPI rich text with its inline images copied to Azure DevOps. */
    private static function content(string $content, array $link, AdoClient $client): string
    {
        if (trim($content) === '') {
            return '';
        }
        $upload_images = Settings::get('push_documents') === '1';

        return ItemBuilder::convertHtml($content, static function (int $documents_id) use ($link, $client, $upload_images): ?string {
            if (!$upload_images) {
                return null;
            }
            $doc = self::uploaded($link, $client, $documents_id);

            return $doc['url'] ?? null;
        });
    }

    private static function fieldLabel(string $field): string
    {
        return match ($field) {
            'name'              => __('Title', 'azuredevops'),
            'status'            => __('Status', 'azuredevops'),
            'priority'          => __('Priority', 'azuredevops'),
            'urgency'           => __('Urgency', 'azuredevops'),
            'impact'            => __('Impact', 'azuredevops'),
            'itilcategories_id' => __('Category', 'azuredevops'),
            'time_to_resolve'   => __('Time to resolve', 'azuredevops'),
            default             => $field,
        };
    }

    private static function fieldValue(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $text = match ($field) {
            'status'            => (string) Ticket::getStatus((int) $value),
            'priority'          => (string) Ticket::getPriorityName((int) $value),
            'urgency'           => (string) Ticket::getUrgencyName((int) $value),
            'impact'            => (string) Ticket::getImpactName((int) $value),
            'itilcategories_id' => (int) $value > 0 ? (string) Dropdown::getDropdownName('glpi_itilcategories', (int) $value) : '',
            'time_to_resolve'   => (string) Html::convDateTime((string) $value),
            default             => (string) $value,
        };

        return trim(str_replace("\u{a0}", ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5)));
    }

    private static function ticketLink(int $tickets_id): string
    {
        $url = ItemBuilder::ticketUrl($tickets_id);

        return preg_match('#^https?://#i', $url)
            ? '<a href="' . self::esc($url) . '">#' . $tickets_id . '</a>'
            : '#' . $tickets_id;
    }

    /** A comment that is too long is cut to its text (cutting HTML would break it). */
    private static function limit(string $html): string
    {
        if (mb_strlen($html) <= self::MAX_COMMENT_CHARS) {
            return $html;
        }
        $text = mb_substr(trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)), 0, self::MAX_COMMENT_CHARS - 20000);

        return '<p>' . nl2br(self::esc($text)) . '</p><p><em>' . self::esc(__('(truncated)', 'azuredevops')) . '</em></p>';
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    // ---------------------------------------------------------- bookkeeping

    private static function finish(array $row, string $state, ?string $message): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->update(self::TABLE, [
            'state'      => $state,
            'last_error' => $message !== null ? mb_substr($message, 0, 1000) : $row['last_error'],
            'date_sent'  => $state === self::STATE_SENT ? date('Y-m-d H:i:s') : null,
        ], ['id' => (int) $row['id']]);
    }

    /**
     * @return bool true = will be retried, false = given up
     */
    private static function retryLater(array $row, string $message): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $attempts = (int) $row['attempts'] + 1;
        $give_up  = $attempts >= self::MAX_ATTEMPTS;
        // 2, 4, 8, 16... minutes, at most one hour.
        $delay    = min(HOUR_TIMESTAMP, 60 * (2 ** $attempts));

        $DB->update(self::TABLE, [
            'attempts'      => $attempts,
            'last_error'    => mb_substr($message, 0, 1000),
            'state'         => $give_up ? self::STATE_FAILED : self::STATE_PENDING,
            'date_next_try' => $give_up ? null : date('Y-m-d H:i:s', time() + $delay),
        ], ['id' => (int) $row['id']]);

        return !$give_up;
    }

    private static function log(?CronTask $task, string $message): void
    {
        Toolbox::logInFile('azuredevops', $message . "\n");
        $task?->log($message);
    }
}
