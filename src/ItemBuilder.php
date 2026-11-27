<?php

namespace GlpiPlugin\Azuredevops;

use CommonITILActor;
use DOMDocument;
use DOMElement;
use Document;
use Dropdown;
use Glpi\RichText\RichText;
use Html;
use Ticket;

/**
 * Builds the content of the work item from a GLPI ticket: title, HTML description (ticket data, the
 * description of the ticket with its inline images), tags, and the relations (parent, link back to the
 * ticket, attachments uploaded to Azure DevOps).
 *
 * Azure DevOps descriptions are HTML like GLPI's, so no format conversion is needed.
 */
final class ItemBuilder
{
    private const MAX_ATTACHMENTS       = 20;
    private const MAX_DESCRIPTION_CHARS = 900000; // the limit of an HTML field is 1,048,576 characters

    public function __construct(private readonly AdoClient $client) {}

    /**
     * @param array<string, mixed>  $project glpi_plugin_azuredevops_projects row
     * @param string|null           $type          work item type to create (null = the project's default)
     * @param array<string, string> $chosen_fields values chosen by the technician for the fields the process requires
     *                                             (already checked by validateFields()); they win over the project's defaults
     *
     * @return array{type: string, fields: array<string, mixed>, relations: array<int, array<string, mixed>>, warnings: string[]}
     */
    public function build(Ticket $ticket, array $project, int $parent_id, string $extra_tags, int $creator_id, array $chosen_fields = [], ?string $type = null): array
    {
        $type = Project::resolveType($project, $type);
        $settings = Settings::all();
        $warnings = [];

        // 1. Attachments first: the inline images of the description need their Azure DevOps URL.
        $uploaded = [];
        if ($settings['upload_attachments'] === '1') {
            $uploaded = $this->uploadDocuments($ticket, (int) $settings['max_attachment_mb'], $warnings);
        }

        // 2. Description
        $body = $this->bodyHtml((string) $ticket->fields['content'], $uploaded);
        $html = $this->header($ticket, $creator_id, $settings['include_people'] === '1') . '<hr>' . $body;
        if (mb_strlen($html) > self::MAX_DESCRIPTION_CHARS) {
            // Cutting HTML in the middle would break it: keep the text only.
            $text = mb_substr(trim(html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5)), 0, self::MAX_DESCRIPTION_CHARS - 20000);
            $html = $this->header($ticket, $creator_id, $settings['include_people'] === '1') . '<hr><p>' . nl2br(self::esc($text))
                . '</p><p><em>' . self::esc(__('(description truncated)', 'azuredevops')) . '</em></p>';
            $warnings[] = __('The ticket description was too long and has been truncated.', 'azuredevops');
        }

        // 3. Fields
        $fields = [
            'System.Title'       => $this->title($ticket, $settings['title_template']),
            'System.Description' => $html,
        ];
        $tags = $this->tags($project, $extra_tags, $warnings);
        if ($tags !== '') {
            $fields['System.Tags'] = $tags;
        }
        if (!empty($project['area_path'])) {
            $fields['System.AreaPath'] = (string) $project['area_path'];
        }
        // Fields required by the process (Priority...): the project's defaults, then what the technician chose.
        foreach (Project::defaultFields($project, $type) as $reference => $value) {
            $fields[$reference] = self::resolve($value, $ticket);
        }
        // The last technician of the ticket (unless a default field of the project says otherwise).
        if (Assignment::isEnabled() && !isset($fields['System.AssignedTo']) && ($mail = Assignment::lastTechnicianMail($ticket->getID())) !== null) {
            $fields['System.AssignedTo'] = $mail;
        }
        // The priority of the ticket, as the table of the project says (GLPI is the reference).
        if (($priority = Project::priorityValue($project, (int) $ticket->fields['priority'])) !== null) {
            $fields[$priority[0]] = $priority[1];
        }
        foreach ($chosen_fields as $reference => $value) {
            $fields[$reference] = $value;
        }

        // 4. Relations: parent, link back to the ticket, attachments
        $relations = [];
        if ($parent_id > 0) {
            $relations[] = [
                'rel'        => 'System.LinkTypes.Hierarchy-Reverse',
                'url'        => $this->client->apiUrl($parent_id),
                'attributes' => ['comment' => sprintf('GLPI ticket #%d', $ticket->getID())],
            ];
        }
        $ticket_url = self::ticketUrl($ticket->getID());
        if (preg_match('#^https?://#i', $ticket_url)) {
            $relations[] = [
                'rel'        => 'Hyperlink',
                'url'        => $ticket_url,
                'attributes' => ['comment' => sprintf('GLPI ticket #%d', $ticket->getID())],
            ];
        }
        foreach ($uploaded as $doc) {
            $relations[] = ['rel' => 'AttachedFile', 'url' => $doc['url'], 'attributes' => ['comment' => $doc['name']]];
        }

        return ['type' => $type, 'fields' => $fields, 'relations' => $relations, 'warnings' => $warnings];
    }

    // ------------------------------------------------------------------ pieces

    /**
     * Replace the placeholders of a default field value: {priority}, {id}, {title}.
     */
    public static function resolve(string $value, Ticket $ticket): string
    {
        $replace = [
            '{id}'       => (string) $ticket->getID(),
            '{title}'    => (string) $ticket->fields['name'],
            '{priority}' => (string) self::azurePriority((int) $ticket->fields['priority']),
        ];
        // The other values are looked up only when the text uses them.
        if (str_contains($value, '{entity}')) {
            $replace['{entity}'] = self::plainName('glpi_entities', (int) $ticket->fields['entities_id']);
        }
        if (str_contains($value, '{category}')) {
            $replace['{category}'] = self::plainName('glpi_itilcategories', (int) $ticket->fields['itilcategories_id']);
        }
        if (str_contains($value, '{requester}')) {
            $requesters = $ticket->getUsers(CommonITILActor::REQUESTER);
            $first      = reset($requesters);
            $replace['{requester}'] = is_array($first) && (int) $first['users_id'] > 0 ? ProjectAccess::userName((int) $first['users_id']) : (string) ($first['alternative_email'] ?? '');
        }

        return strtr($value, $replace);
    }

    private static function plainName(string $table, int $id): string
    {
        if ($id < 0 || ($id === 0 && $table !== 'glpi_entities')) {
            return '';
        }
        $name = html_entity_decode(strip_tags((string) Dropdown::getDropdownName($table, $id)), ENT_QUOTES | ENT_HTML5);

        return trim(str_replace("\u{a0}", ' ', $name));
    }

    /**
     * The fields the process requires for a type, as offered in the creation form: each with the values it
     * is limited to and the value to preselect: the project's default (placeholders resolved for this ticket), else the
     * process's own default, else, for the Priority, the one matching the priority of the ticket.
     *
     * @param array<string, mixed> $project
     *
     * @return array<int, array{ref: string, name: string, allowed: string[], value: string}>
     */
    public static function formFields(array $project, Ticket $ticket, ?string $type = null): array
    {
        $configured = array_change_key_case(Project::defaultFields($project, $type), CASE_LOWER);
        $out        = [];
        foreach (Project::requiredFields($project, $type) as $field) {
            if ($field['hidden']) {
                continue;   // the administrator chose not to ask it in the ticket (its default value, if any, still applies)
            }
            $value = '';
            if (isset($configured[strtolower($field['ref'])])) {
                $value = self::resolve($configured[strtolower($field['ref'])], $ticket);
            } elseif ($field['default'] !== null) {
                $value = $field['default'];
            } elseif (strcasecmp($field['ref'], 'Microsoft.VSTS.Common.Priority') === 0) {
                $suggested = (string) self::azurePriority((int) $ticket->fields['priority']);
                if ($field['allowed'] === [] || in_array($suggested, $field['allowed'], true)) {
                    $value = $suggested;
                }
            }
            $out[] = ['ref' => $field['ref'], 'name' => $field['name'], 'allowed' => $field['allowed'], 'value' => $value];
        }

        return $out;
    }

    /**
     * Check the values chosen in the creation form: only the fields the project lists as required can be set, with one of
     * the values the process allows. Empty values are dropped (the project's default, or Azure DevOps's own, applies).
     *
     * @param array<string, mixed> $project
     * @param array<string, mixed> $submitted reference name => value
     *
     * @return array<string, string>
     *
     * @throws \RuntimeException
     */
    public static function validateFields(array $project, array $submitted, ?string $type = null): array
    {
        $known = [];
        foreach (Project::requiredFields($project, $type) as $field) {
            if (!$field['hidden']) {
                $known[strtolower($field['ref'])] = $field;
            }
        }

        $chosen = [];
        foreach ($submitted as $reference => $value) {
            $reference = (string) $reference;
            if (!is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $value = trim((string) $value);
            $field = $known[strtolower($reference)] ?? null;
            if ($field === null) {
                throw new \RuntimeException(sprintf(__('This field cannot be set from the ticket: %s', 'azuredevops'), $reference));
            }
            if ($field['allowed'] !== [] && !in_array($value, $field['allowed'], true)) {
                throw new \RuntimeException(sprintf(__('The value "%1$s" is not allowed for the field %2$s.', 'azuredevops'), $value, $field['name']));
            }
            $chosen[$field['ref']] = $value;
        }

        return $chosen;
    }

    /**
     * Priority of the ticket (GLPI: 1 very low ... 5 very high, 6 major) as an Azure DevOps priority
     * (1 = most urgent ... 4 = lowest), the scale of the standard processes.
     */
    public static function azurePriority(int $glpi_priority): int
    {
        return match (true) {
            $glpi_priority >= 5 => 1,
            $glpi_priority === 4 => 2,
            $glpi_priority === 3 => 3,
            default => 4,
        };
    }

    private function title(Ticket $ticket, string $template): string
    {
        $template = $template !== '' ? $template : Settings::DEFAULTS['title_template'];
        $title    = strtr($template, [
            '{id}'    => (string) $ticket->getID(),
            '{title}' => (string) $ticket->fields['name'],
        ]);
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);

        return mb_substr($title, 0, 255);
    }

    /**
     * The tags to send: the project's default ones and those chosen in the ticket, without duplicates. When the project
     * only allows existing tags (an account that cannot create tags, such as a Stakeholder), the others are left out and
     * the technician is told.
     *
     * @param array<string, mixed> $project
     * @param string[]             $warnings
     */
    private function tags(array $project, string $extra, array &$warnings): string
    {
        $tags = [];
        foreach (explode(',', str_replace(';', ',', ((string) ($project['default_tags'] ?? '')) . ',' . $extra)) as $tag) {
            $tag = trim($tag);
            if ($tag !== '' && !isset($tags[mb_strtolower($tag)])) {
                $tags[mb_strtolower($tag)] = $tag; // first spelling wins
            }
        }

        if ($tags !== [] && !empty($project['restrict_tags'])) {
            try {
                $existing = [];
                foreach (Project::tags($project) as $name) {
                    $existing[mb_strtolower($name)] = $name;
                }
                foreach ($tags as $key => $tag) {
                    if (isset($existing[$key])) {
                        $tags[$key] = $existing[$key];   // the spelling of Azure DevOps
                    } else {
                        unset($tags[$key]);
                        $warnings[] = sprintf(__('The tag "%s" was left out: it does not exist in Azure DevOps.', 'azuredevops'), $tag);
                    }
                }
            } catch (AdoException $e) {
                // Not able to check: send them as chosen, and say so.
                $warnings[] = sprintf(__('The tags could not be checked against Azure DevOps (%s): they were sent as chosen.', 'azuredevops'), $e->getMessage());
            }
        }

        return implode('; ', $tags);
    }

    /**
     * HTML of the ticket description: safe HTML, images pointing to the uploaded attachments, absolute links.
     *
     * @param array<int, array{url: string, name: string}> $uploaded indexed by GLPI document id
     */
    private function bodyHtml(string $content, array $uploaded): string
    {
        if ($content === '') {
            return '<p><em>' . self::esc(__('(no description)', 'azuredevops')) . '</em></p>';
        }

        $out = self::convertHtml($content, static fn(int $docid): ?string => $uploaded[$docid]['url'] ?? null);

        return trim($out) !== '' ? $out : '<p><em>' . self::esc(__('(no description)', 'azuredevops')) . '</em></p>';
    }

    /**
     * GLPI rich text (ticket description, followup...) as HTML for Azure DevOps: safe HTML, inline images pointing to the
     * URL given by $image_url (an attachment uploaded to Azure DevOps), the other relative links made absolute.
     *
     * @param callable(int): ?string $image_url GLPI document id => URL of its copy in Azure DevOps (null = keep a GLPI link)
     */
    public static function convertHtml(string $content, callable $image_url): string
    {
        if ($content === '') {
            return '';
        }
        if (!RichText::isRichTextHtmlContent($content)) {
            return '<p>' . nl2br(self::esc($content)) . '</p>';
        }

        $html = RichText::getSafeHtml($content);
        $dom  = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><div id="adowrap">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $origin = self::origin();
        foreach (iterator_to_array($dom->getElementsByTagName('img')) as $img) {
            /** @var DOMElement $img */
            $src = html_entity_decode($img->getAttribute('src'));
            $url = preg_match('/docid=(\d+)/', $src, $m) ? $image_url((int) $m[1]) : null;
            if ($url !== null && $url !== '') {
                $img->setAttribute('src', $url);
            } elseif (str_starts_with($src, '/') && $origin !== '') {
                $img->setAttribute('src', $origin . $src);
            }
        }
        foreach (iterator_to_array($dom->getElementsByTagName('a')) as $a) {
            /** @var DOMElement $a */
            $href = $a->getAttribute('href');
            if (str_starts_with($href, '/') && !str_starts_with($href, '//') && $origin !== '') {
                $a->setAttribute('href', $origin . $href);
            }
        }

        $wrap = $dom->getElementById('adowrap') ?? $dom->documentElement;
        $out  = '';
        foreach ($wrap->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }

        return $out;
    }

    private function header(Ticket $ticket, int $creator_id, bool $include_people): string
    {
        $id  = $ticket->getID();
        $url = self::ticketUrl($id);

        $link    = '<a href="' . self::esc($url) . '">#' . $id . '</a>';
        $creator = $creator_id > 0 ? ProjectAccess::userName($creator_id) : '';
        $when    = Html::convDateTime(date('Y-m-d H:i:s'));
        $intro   = $creator !== ''
            ? sprintf(__('Created from GLPI ticket %1$s by %2$s on %3$s', 'azuredevops'), $link, self::esc($creator), self::esc($when))
            : sprintf(__('Created from GLPI ticket %1$s on %2$s', 'azuredevops'), $link, self::esc($when));

        $rows = [
            [__('Ticket', 'azuredevops'), $link, true],
            [__('Opened on', 'azuredevops'), Html::convDateTime($ticket->fields['date']), false],
            [__('Status', 'azuredevops'), Ticket::getStatus((int) $ticket->fields['status']), false],
            [__('Priority', 'azuredevops'), Ticket::getPriorityName((int) $ticket->fields['priority']), false],
            [__('Urgency', 'azuredevops'), Ticket::getUrgencyName((int) $ticket->fields['urgency']), false],
            [__('Impact', 'azuredevops'), Ticket::getImpactName((int) $ticket->fields['impact']), false],
        ];

        $category = $this->dropdownName('glpi_itilcategories', (int) $ticket->fields['itilcategories_id']);
        if ($category !== '') {
            $rows[] = [__('Category', 'azuredevops'), $category, false];
        }
        $entity = $this->dropdownName('glpi_entities', (int) $ticket->fields['entities_id']);
        if ($entity !== '') {
            $rows[] = [__('Entity', 'azuredevops'), $entity, false];
        }

        if ($include_people) {
            $requesters = $this->actorNames($ticket, CommonITILActor::REQUESTER);
            if ($requesters !== '') {
                $rows[] = [__('Requester', 'azuredevops'), $requesters, false];
            }
            $assignees = $this->actorNames($ticket, CommonITILActor::ASSIGN);
            if ($assignees !== '') {
                $rows[] = [__('Assigned to', 'azuredevops'), $assignees, false];
            }
        }

        $table = '<table><tbody>';
        foreach ($rows as [$label, $value, $is_html]) {
            $table .= '<tr><td><b>' . self::esc((string) $label) . '</b></td><td>' . ($is_html ? $value : self::esc((string) $value)) . '</td></tr>';
        }
        $table .= '</tbody></table>';

        return '<blockquote>' . $intro . '</blockquote>' . $table;
    }

    private function actorNames(Ticket $ticket, int $type): string
    {
        $names = [];
        foreach ($ticket->getUsers($type) as $actor) {
            if ((int) $actor['users_id'] > 0) {
                $names[] = ProjectAccess::userName((int) $actor['users_id']);
            } elseif (!empty($actor['alternative_email'])) {
                $names[] = $actor['alternative_email'];
            }
        }
        foreach ($ticket->getGroups($type) as $group) {
            $name = $this->dropdownName('glpi_groups', (int) $group['groups_id']);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return implode(', ', array_filter($names));
    }

    private function dropdownName(string $table, int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        $name = html_entity_decode(strip_tags((string) Dropdown::getDropdownName($table, $id)), ENT_QUOTES | ENT_HTML5);

        return trim(str_replace("\u{a0}", ' ', $name));
    }

    // ------------------------------------------------------------- attachments

    /**
     * Upload the documents linked to the ticket to Azure DevOps.
     *
     * @param string[] $warnings
     *
     * @return array<int, array{url: string, name: string}> indexed by GLPI document id
     */
    private function uploadDocuments(Ticket $ticket, int $max_mb, array &$warnings): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $uploaded = [];
        $max_size = max(1, $max_mb) * 1024 * 1024;
        $count    = 0;

        $iterator = $DB->request([
            'SELECT'     => ['glpi_documents.id'],
            'FROM'       => 'glpi_documents_items',
            'INNER JOIN' => ['glpi_documents' => ['FKEY' => ['glpi_documents_items' => 'documents_id', 'glpi_documents' => 'id']]],
            'WHERE'      => ['glpi_documents_items.itemtype' => 'Ticket', 'glpi_documents_items.items_id' => $ticket->getID()],
            'GROUPBY'    => ['glpi_documents.id'],
            'ORDER'      => ['glpi_documents.id ASC'],
        ]);

        foreach ($iterator as $row) {
            $doc = new Document();
            if (!$doc->getFromDB((int) $row['id']) || empty($doc->fields['filepath'])) {
                continue; // link-only document (URL) or unreadable
            }
            $name = (string) ($doc->fields['filename'] ?: basename((string) $doc->fields['filepath']));
            $path = GLPI_DOC_DIR . '/' . $doc->fields['filepath'];

            if ($count >= self::MAX_ATTACHMENTS) {
                $warnings[] = sprintf(__('Attachment not copied (limit of %d files): %s', 'azuredevops'), self::MAX_ATTACHMENTS, $name);
                continue;
            }
            if (!is_readable($path)) {
                $warnings[] = sprintf(__('Attachment not found on disk: %s', 'azuredevops'), $name);
                continue;
            }
            if (filesize($path) > $max_size) {
                $warnings[] = sprintf(__('Attachment not copied (larger than %d MB): %s', 'azuredevops'), $max_mb, $name);
                continue;
            }

            try {
                $res = $this->client->uploadAttachment($path, $name);
                $uploaded[(int) $doc->getID()] = ['url' => $res['url'], 'name' => $name];
                $count++;
            } catch (AdoException $e) {
                // A failed upload must not prevent the creation, but the user is told.
                if ($e->isGlobal() && $e->getKind() !== AdoException::SERVER) {
                    throw $e;
                }
                $warnings[] = sprintf(__('Attachment not copied (%1$s): %2$s', 'azuredevops'), $e->getMessage(), $name);
            }
        }

        return $uploaded;
    }

    // -------------------------------------------------------------------- urls

    public static function baseUrl(): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
    }

    /** Scheme + host (+ port) of GLPI, to make the relative links of the ticket absolute. */
    private static function origin(): string
    {
        $parts = parse_url(self::baseUrl());
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public static function ticketUrl(int $id): string
    {
        // url_base already contains the GLPI root path, so the path is built without root_doc.
        return self::baseUrl() . '/front/ticket.form.php?id=' . $id;
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
