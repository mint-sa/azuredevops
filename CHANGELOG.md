# Changelog

Release checklist: bump `PLUGIN_AZUREDEVOPS_VERSION` in `setup.php`, add the version (compatibility and `download_url`) to `azuredevops.xml`, update this file, tag and publish a release with the `glpi-azuredevops-<version>.tar.bz2` archive.

## 1.0.17
- **The assignment follows on both sides**, matched by e-mail (default e-mail of the GLPI user, or its login when it is an e-mail):
  - GLPI → Azure DevOps: the work item is assigned to the **last technician** assigned to the ticket, at the creation and each time a technician is added or removed (through the queue). Groups are ignored; a ticket without a technician with an e-mail leaves the work item as it is. A person unknown to Azure DevOps is given up at once and shown in the queue, without holding up the comments.
  - Azure DevOps → GLPI: the person assigned in Azure DevOps is **added** to the technicians of the ticket (the others stay); nothing when nobody is assigned or when no GLPI user has that e-mail (logged).
  - No ping-pong: the technician added by the plugin is not sent back, the assignee set by the plugin is not taken for a change made in Azure DevOps. A linked work item, or one that existed at the update, has its current assignee recorded at the first check, not added.
  - Switch in the tab *After the creation* (on by default).
- Comments of Azure DevOps: their HTML is asked for (`$expand=renderedText`): the comment editor of Azure DevOps stores Markdown, they came back empty. They are also read again when the work item changed since the last check (a comment deleted then another one written left the number of comments unchanged).
- Update from 1.0.16: a column `ado_assigned` is added to the links (empty for the existing ones).

## 1.0.16
- **The status given in GLPI moves the work item**: second table in the tab *Work items* of the project, *GLPI status => state of the work item*, for *New*, *Processing (assigned)*, *Processing (planned)* and *Pending* (*Solved* and *Closed* are not offered: the end of the work is decided in Azure DevOps). Sent within a minute through the queue, with the current status of the ticket. Nothing is changed when the state of the work item already stands for that status in the first table (05, 06, 07… all mean *Processing (planned)*: the work item is not pulled back), nor when the work is over in Azure DevOps. A state refused by Azure DevOps is given up at once and shown in the queue. The statuses the plugin gives itself (from the state of the work item) are not sent back, and the state set this way is not taken for a change made in Azure DevOps: no ping-pong.
- **The comments written in Azure DevOps come back as followups** of the ticket (private by default; public or off in the tab *After the creation*): author, date, link to the work item; their images, stored in Azure DevOps, become links. Read at each check, only when the number of comments of the work item changed. Not brought back: the comments the plugin wrote itself, deleted ones, and the ones a work item already had when it was linked to the ticket or when the plugin was updated to 1.0.16.
- **Opening the tab of the ticket checks its work items** that were not checked for a minute (at most 5): state, status and comments are up to date without pressing *Refresh*.
- A required field filled by the priority of the ticket is shown as such in the tab *Fields* (it was shown as needing a value).
- Update from 1.0.15: a column `status_map` (projects), two columns `last_comment_id` and `comment_count` (links, left empty for the existing links so that their past comments are not brought back), a table `glpi_plugin_azuredevops_comments`.

## 1.0.15
- **A field of the work item follows the priority of the ticket**: tab *Fields* of the project, section *Priority of the work item*. Give the reference name of the field (a custom picklist such as `Custom.Priorite` works; the list fields read from Azure DevOps are suggested) and its value for each of the 6 GLPI priorities (the allowed values of the field are suggested).
  - Set when the work item is created (after the default fields; a value the technician chooses in the ticket still wins) and each time the priority of the ticket changes, through the queue of 1.0.13: GLPI is the reference, a value changed in Azure DevOps is overwritten at the next change of the ticket. The summary comment is still added.
  - A value or a field refused by Azure DevOps is given up at once (no retry: it is a setting to fix) and shown in the queue of the *After the creation* tab; the comments of the work item are not held up.
  - Epics/Features (followup only) are left alone; nothing is queued for a project without a priority field.
- Update from 1.0.14: two columns `priority_field`, `priority_map` are added to the projects; nothing else changes.

## 1.0.14
- **The status of the ticket follows the state of its work item**, as a table of the project says: tab *Work items* of the project, one line per state read from Azure DevOps (custom states included, e.g. *04 A Developper*), each with the GLPI status the ticket takes (*New*, *Processing (assigned)*, *Processing (planned)*, *Pending*, *Solved*) or *No change*. The statuses of GLPI cannot be renamed or added to: this table links the development workflow to the support one.
  - The status is applied when the state of the work item changes (checked every 5 minutes); a status set by hand stays until the next change of state.
  - Several work items on the ticket: *Pending* if one of them is pending, otherwise the least advanced status.
  - A state set to *Solved* ends the work item like a done state, whatever its category (an *Abandoned* state is usually in the *Removed* category, which otherwise only stops the follow-up): the ticket is solved once all its work items are over, even when *solve the ticket* is off in *When a work item is done*.
  - A solved or closed ticket is never reopened; Epics and Features (followup only) do not change the status; GLPI does not recompute the status from the technicians; the change is not sent back to Azure DevOps as a comment.
  - Without a table (the default), nothing changes.
- Update from 1.0.13: a column `state_map` is added to the projects; nothing else changes.

## 1.0.13
- **What is added to a ticket after its work items were created is sent to them**, so developers who only work in Azure DevOps see it (it was a one-shot copy at the creation). For every work item of the ticket that is still followed:
  - **followups, tasks and solutions become comments** of the work item: author, date, link to the ticket, HTML text with its inline images, *private* when they are; a task also shows its state and duration;
  - **changes of the ticket become a summary comment**: title, description (the new one is quoted in full), status, priority, urgency, impact, category, time to resolve, with the old and the new value. The fields of the work item are never overwritten;
  - **files** added to the ticket or to its followups, tasks and solutions are **attached** to the work item (each file once, within the maximum size of the *Work item creation* tab) and listed in the comment; the images of their texts are shown inline.
- **Nothing is sent while the technician saves**: the GLPI hooks only queue the changes; a new automatic action, **PushToWorkItems** (every minute), sends them in order. When Azure DevOps cannot be reached or refuses the token, nothing is lost: the change is retried with a growing delay (2, 4, 8… minutes, at most one hour), the next changes of the same work item wait so the order is kept, and it is given up after 8 attempts (logged in `files/_log/azuredevops.log`).
- **What the plugin writes itself** (traces of creation, followups and solution at closure) is not sent back.
- New tab **After the creation** in *Setup > Plugins > Azure DevOps*: one switch for each kind of content (all on by default) and the state of the queue (waiting, sent, given up).
- The comments use the *comments* API of Azure DevOps, only published as a preview (`api-version=7.1-preview.4`); attaching files to an existing work item needs the same right as creating one (*Edit work items in this node*).
- The plugin now lives in the repository of Mint SA: `https://github.com/mint-sa/azuredevops` (homepage, logo and downloads of `azuredevops.xml`).
- Update from 1.0.12: two tables are added (`glpi_plugin_azuredevops_outbox`, `glpi_plugin_azuredevops_documents`) and the automatic action is registered; nothing else changes. What was added to tickets before the update is not sent.

## 1.0.12
- **The *Rights by profile* tab lists every profile.** It only listed the profiles of the standard interface, so a profile created afterwards did not show up when GLPI had given it the *simplified* interface, which is the default of a new profile. Those profiles cannot use the plugin (it is for technicians): they are now listed too, marked with their interface, with their boxes disabled and a note saying how to give them rights (set their interface to the standard one in *Administration > Profiles*). Rights are never stored for them, even by a forged request. Profiles of the standard interface, new ones included, are edited as before.
- **The completion tab is called "When a work item is done"** (it was "… on Azure DevOps", in English and in French: "Quand un élément de travail est terminé"), as the card inside it. A new check makes sure that every tab and the card it shows have the same name, in every language.
- Update from 1.0.11: nothing to migrate.

## 1.0.11
- **The administration is GLPI's standard page, with the tabs on the left, one per zone of settings** (like the profile page and the other administration pages), instead of one long page. *Setup > Plugins > Azure DevOps* has five tabs: **Azure DevOps projects**, **Work item creation**, **When a work item is done on Azure DevOps**, **Advanced** and **Rights by profile**.
- **The page of a project has its own tabs too**: **Connection**, **Work items**, **Fields and tags** and **Who can use this project**. A new project starts with its Connection only (the other zones need a saved project) and is created restricted, so nobody can use it until users or groups are chosen.
- **Each tab is a form of its own and only saves its zone**: what belongs to another tab, or to no setting, is ignored even if it is sent; a form with an invalid value is refused as a whole, with a message; the tab you saved is the one shown again. Nothing changes for the settings already stored.
- *Fix of the translation tool*: `tools/locales.py` now scans the sub-folders of `templates/` (it would have dropped the translations of the new templates as "obsolete"), and a new check compares the catalogues with an independent scan of all the files.
- *Fix*: the **first** connection test of a project now reads the required fields of the types it has just discovered; before, the types offered were worked out from the (still empty) previous cache, so nothing was read until the next test or until a type was chosen in a ticket.
- Update from 1.0.10: nothing to migrate.

## 1.0.10
- **Fix: the logo now shows in GLPI.** GLPI reads the logo of a plugin from a file named exactly `logo.png` at the root of the plugin (the plugin list serves it), not from the address of the descriptor. The 1.0.9 logo was called `azuredevops.png`, so GLPI did not find it. The file is now `logo.png`, and `<logo>` in `azuredevops.xml` points to it (it is used by the plugins directory).
- A test now checks that GLPI serves the logo of the plugin, and that the package contains `logo.png`.
- Update from 1.0.9: nothing to migrate.

## 1.0.9
- **No action is possible on a solved or closed ticket** (or one in the trash): the tab shows its links but no form and no *Refresh* / *Unlink* button, with a note, and the server refuses a create, link, refresh or unlink sent anyway (a forged request included), before anything is sent to Azure DevOps. If the ticket is reopened, the actions are available again. The automatic follow-up of the work items is not affected.
- **The tab and the rights tab of the profiles are called "Azure DevOps"** (they were "Azure DevOps work items" / "Éléments de travail Azure DevOps"), like the card inside the tab. The icon of the tab is unchanged.
- **Colour logo of the plugin** (`azuredevops.png`, the Azure glyph of the tab icon in Azure blue), referenced by the new `<logo>` tag of `azuredevops.xml`.
- **Fix: the plugin name tag of `azuredevops.xml` was `<n>` instead of `<name>`** (since 1.0.0), so the plugin directory could not read its name.
- French and English catalogues checked for consistency (all strings translated, same placeholders, "élément de travail" everywhere); three French messages about the parent work item were harmonised. New tests check the language catalogues and the package (xml, logo, versions, changelog).
- Update from 1.0.8: nothing to migrate.

## 1.0.8
- **A required field that is not really one can be left out of the ticket.** Azure DevOps reports as required some fields that its own form does not ask (hidden from the layout, or filled in by the process with a default value). In the project, each required field now has an **Ask in the ticket** box (ticked by default), and a column shows the **default value given by the process** to help decide. A field left unticked is no longer asked in the ticket; its default value from the project, if any, still applies. The choice is kept per type and survives the next saves and refreshes.
- **The list of the types stays up to date by itself**: when a ticket is opened, the list is read again from Azure DevOps if it is more than an hour old (one request), so a type added or removed in Azure DevOps shows up without any test of the connection. The required fields already read are kept for a day, then read again when the type is next chosen. A failure of Azure DevOps changes nothing and is retried five minutes later.
- **A *Refresh the types and fields from Azure DevOps* button** on the project page does it at once, without saving or testing anything else, and shows when the types were last read.
- Update from 1.0.7: one column is added to the projects table; every required field stays asked until unticked.

## 1.0.7
- **Tags: the tags that exist in the project in Azure DevOps are offered** in the creation form (a list that searches as you type), with the possibility to type a new one. They are read from Azure DevOps and kept five minutes. The *Default tags* of the project use the same list.
- New project option **Only send tags that already exist in Azure DevOps**, for an account that cannot create tags (the Stakeholder access level): the other tags are left out and the technician is told, instead of making the creation fail. In the ticket only existing tags can then be chosen; if the list cannot be read, the work item is created anyway and the technician is warned.
- Default fields can take values from GLPI: `{entity}` (entity of the ticket), `{category}` (its category) and `{requester}` (its first requester), next to `{priority}`, `{id}` and `{title}` — for example `Custom.Client = {entity}` to fill a customer field.
- Update from 1.0.6: one column is added to the projects table.

## 1.0.6
- **Every type of the project is now offered in the ticket by default** (User Story, Bug, Task, Epic...), as read from Azure DevOps at the connection test, the default type first. In 1.0.5 only the default type was offered unless other types were picked in the project: that was not what was asked for.
- Restricting the list is now an explicit option of the project: *Only offer some types in the ticket*, then the types to offer (the default type is always offered).
- **The required fields of a type are read when it is first chosen in a ticket** (a message says they are being read), and kept: a type that was not read at the connection test, or added later in Azure DevOps, works without going back to the configuration. An error of Azure DevOps is shown instead of the fields.
- Update from 1.0.5: one column is added to the projects table. Projects that had other types picked in 1.0.5 now offer every type; tick *Only offer some types in the ticket* to keep a short list.

## 1.0.5
- **The type of work item is chosen in the ticket** (User Story, Bug...), next to the project: a *Type* list in the creation form, filled with the types the project offers. If none is chosen, the project's **default type** is created.
- Per project, *Default type of work item* and **Other types the technician can choose in the ticket** (picked among the types read from Azure DevOps; empty = only the default type, as before).
- **Each type has its own required fields**: the connection test reads them for every offered type, the project page lists them per type, and the form of the ticket shows those of the chosen type (a Bug is not asked what a User Story is).
- *Default fields* can target a type: `Bug: Microsoft.VSTS.Common.Severity = 2 - High` (lines without a type apply to every type).
- A ticket can have an open User Story **and** an open Bug in the same project; a second one of the same type is blocked. Searching an existing work item to link also finds the offered types.
- What the form sends is checked on the server: the type must be offered by the project.
- Update from 1.0.4: one column is added to the projects table; existing projects keep creating their configured type only.

## 1.0.4
- **The creation form offers the fields the process requires** (Priority...), next to the project and the parent: a list of the values the process allows (read from Azure DevOps at the connection test), or a text box when there is no list. The value is preselected from the project's *Default fields* if any, else from the process's own default, else, for the Priority, from the priority of the ticket. The technician can change it for each work item.
- What is sent is checked on the server: only the fields the project lists as required can be set from the ticket, with one of the allowed values; an empty choice falls back on the project's default.
- The project's *Default fields* remain the way to give a value to a field without asking the technician.

## 1.0.3
- **Fields required by the process** (`TF401320: Rule Error for field Priority...`): a custom process can make fields such as Priority mandatory, with a list of allowed values, and the work item could not be created. New per-project setting **Default fields** (`Reference.Name = value`, one per line) with the placeholders `{priority}` (the ticket's priority on the Azure DevOps scale, 1 = most urgent to 4 = lowest), `{id}` and `{title}`.
- *Save and test the connection* now **reads the required fields of the type to create** (with their allowed values) and lists them in the project, showing which ones still need a value, so that all of them can be filled in at once (Azure DevOps reports only the first error).
- When Azure DevOps refuses a creation because of such a rule, the message says where to set the value.
- Update from 1.0.2: one column is added to the projects table.

## 1.0.2
- **The message of Azure DevOps is no longer lost on server errors (HTTP 5xx)**: it is shown in GLPI and recorded on the link, like for the other errors. Failures of the creation, linking and search are also written to `files/_log/azuredevops.log`.
- The parent / work item search lists show the Azure DevOps error instead of an empty list.
- Help on the **Stakeholder** access level (it can only use tags that already exist, which can make the creation fail while the default tag `glpi` does not exist) and a clearer step-by-step for the Entra application, in the form and in the README: where to click in Microsoft Entra and in Azure DevOps.

## 1.0.1
- **Microsoft Entra application as an alternative to the personal access token**, chosen per project. A PAT belongs to a person and stops working when that account is disabled; an Entra application (service principal) is not tied to anybody. The plugin signs in with the client credentials (tenant ID, application ID, client secret), keeps the access token (encrypted) while it is valid, renews it before it expires, and retries once with a new one if Azure DevOps refuses it early.
- The client secret is stored encrypted and never sent back to the browser; both modes can be filled in, the selected one is used.
- Clear errors: the reason given by Entra (wrong or expired secret) on one line, and a hint when the application was not added to the organization.
- New advanced setting: Microsoft Entra sign-in address (sovereign clouds).
- Update from 1.0.0: six columns are added to the projects table; existing projects stay in personal-token mode, nothing else changes.
- The PAT help now lists the **Project and Team (Read)** scope next to **Work Items (Read & write)**.

## 1.0.0
- First release: create an Azure DevOps work item from a ticket (title template, HTML description, inline images and attachments, hyperlink back to the ticket, tags, area path), optionally under an Epic / Feature; link existing work items; check them every 5 minutes and act on the ticket (followup / solution) through GLPI's own objects.
- **One access token per project**, stored encrypted (GLPI's key) and never sent back to the browser; per-project work item type, possible parents, "followup only" types, done categories.
- **Access by group and by user for each project** (or open to every technician); links and actions limited, server-side, to the projects the technician may use.
- A ticket is solved (and the requester informed) only when **all** its work items are done; Epics and Features only add a private followup. The same Epic can be linked to many tickets.
- State categories (Proposed, InProgress, Resolved, Completed, Removed) are read from the project's process template: custom states and processes work without configuration.
- A problem with one project (expired token...) is recorded for it and does not stop the others.
- English (`en_GB`, `en_US`) and French (`fr_FR`); the user's language if translated, otherwise English.
