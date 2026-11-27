#!/bin/sh
# Simulates an update from an older installed version and checks that nothing is lost (projects, tokens, access lists,
# links, rights chosen by the administrators). Needs the plugin installed with some data (run integration.php first).
GLPI_ROOT="${GLPI_ROOT:-/opt/glpi}"
cd "$GLPI_ROOT" || exit 2
Q="mysql -uroot glpi -N -e"
fail=0
check() { if [ "$2" = "$3" ]; then echo "  ok   - $1"; else echo "  FAIL - $1 [got '$2', expected '$3']"; fail=1; fi; }

projects=$($Q "select count(*) from glpi_plugin_azuredevops_projects")
links=$($Q "select count(*) from glpi_plugin_azuredevops_links")
access=$($Q "select (select count(*) from glpi_plugin_azuredevops_projects_users)+(select count(*) from glpi_plugin_azuredevops_projects_groups)")
tokens=$($Q "select md5(group_concat(token order by id)) from glpi_plugin_azuredevops_projects")
echo "before: $projects projects, $links links, $access access rows"

# 1.0.0 had none of the Entra columns
$Q "alter table glpi_plugin_azuredevops_projects drop column auth_mode, drop column tenant_id, drop column client_id, drop column client_secret, drop column access_token, drop column access_token_expires, drop column default_fields, drop column offered_types, drop column restrict_types, drop column restrict_tags, drop column hidden_fields"
# MariaDB keeps dropped columns in the table definition until it is rebuilt, and the Row size limit counts them: rebuild
$Q "alter table glpi_plugin_azuredevops_projects force"
$Q "update glpi_profilerights set rights=1 where name='plugin_azuredevops_workitem' and profiles_id=4; delete from glpi_configs where context='plugin:azuredevops' and name='creation_followup_private'; update glpi_plugins set version='1.0.0' where directory='azuredevops';"
# 1.0.12 had no queue, no automatic action to send it, no push_* settings (an administrator's choice must be kept)
$Q "alter table glpi_plugin_azuredevops_projects drop column state_map, drop column priority_field, drop column priority_map, drop column status_map"
$Q "alter table glpi_plugin_azuredevops_links drop column last_comment_id, drop column comment_count, drop column ado_assigned"
$Q "drop table if exists glpi_plugin_azuredevops_comments"
$Q "drop table if exists glpi_plugin_azuredevops_outbox, glpi_plugin_azuredevops_documents; delete from glpi_crontasks where itemtype like '%Azuredevops%' and name='PushToWorkItems'; delete from glpi_configs where context='plugin:azuredevops' and name in ('push_followups','push_documents'); update glpi_configs set value='0' where context='plugin:azuredevops' and name='push_ticket_changes';"
rm -rf files/_cache/*
php bin/console plugin:install azuredevops --username=glpi --allow-superuser -n >/dev/null 2>&1   # first call only marks it "to update"
php bin/console plugin:install azuredevops --username=glpi --allow-superuser -n >/dev/null 2>&1
php bin/console plugin:activate azuredevops --allow-superuser -n >/dev/null 2>&1

check "plugin active (state 1) and version current" "$($Q "select concat(state,'/',version) from glpi_plugins where directory='azuredevops'")" "1/$(sed -n "s/.*define('PLUGIN_AZUREDEVOPS_VERSION', '\(.*\)');.*/\1/p" plugins/azuredevops/setup.php)"
check "rights chosen by the administrators are kept" "$($Q "select rights from glpi_profilerights where name='plugin_azuredevops_workitem' and profiles_id=4")" "1"
check "missing setting added back" "$($Q "select count(*) from glpi_configs where context='plugin:azuredevops' and name='creation_followup_private'")" "1"
check "two automatic actions (check the work items, send the changes)" "$($Q "select group_concat(name order by name) from glpi_crontasks where itemtype like '%Azuredevops%'")" "CheckWorkItems,PushToWorkItems"
check "1.0.16: second table, comment columns and table added" "$($Q "select (select count(*) from information_schema.columns where table_schema=database() and ((table_name='glpi_plugin_azuredevops_projects' and column_name='status_map') or (table_name='glpi_plugin_azuredevops_links' and column_name in ('last_comment_id','comment_count')))) + (select count(*) from information_schema.tables where table_schema=database() and table_name='glpi_plugin_azuredevops_comments')")" "4"
check "1.0.17: the assignee column is added, empty for the existing links" "$($Q "select count(*) from glpi_plugin_azuredevops_links where ado_assigned is not null")" "0"
check "1.0.16: the existing links do not bring back their past comments" "$($Q "select count(*) from glpi_plugin_azuredevops_links where last_comment_id is not null")" "0"
check "the priority field and table of 1.0.15 are added to the projects" "$($Q "select count(*) from information_schema.columns where table_schema=database() and table_name='glpi_plugin_azuredevops_projects' and column_name in ('priority_field','priority_map')")" "2"
check "the state table of 1.0.14 is added to the projects" "$($Q "select count(*) from information_schema.columns where table_schema=database() and table_name='glpi_plugin_azuredevops_projects' and column_name='state_map'")" "1"
check "the queue tables of 1.0.13 are created" "$($Q "select count(*) from information_schema.tables where table_schema=database() and table_name in ('glpi_plugin_azuredevops_outbox','glpi_plugin_azuredevops_documents')")" "2"
check "the new settings are added (on), the one already set is kept" "$($Q "select group_concat(concat(name,'=',value) order by name) from glpi_configs where context='plugin:azuredevops' and name like 'push%'")" "push_documents=1,push_followups=1,push_ticket_changes=0"
check "the Entra and default-fields columns are added back" "$($Q "select count(*) from information_schema.columns where table_schema=database() and table_name='glpi_plugin_azuredevops_projects' and column_name in ('auth_mode','tenant_id','client_id','client_secret','access_token','access_token_expires','default_fields','offered_types','restrict_types','restrict_tags','hidden_fields')")" "11"
check "existing projects are in personal-token mode" "$($Q "select count(*) from glpi_plugin_azuredevops_projects where auth_mode='pat'")" "$projects"
check "projects kept" "$($Q "select count(*) from glpi_plugin_azuredevops_projects")" "$projects"
check "tokens untouched" "$($Q "select md5(group_concat(token order by id)) from glpi_plugin_azuredevops_projects")" "$tokens"
check "access lists kept" "$($Q "select (select count(*) from glpi_plugin_azuredevops_projects_users)+(select count(*) from glpi_plugin_azuredevops_projects_groups)")" "$access"
check "links kept" "$($Q "select count(*) from glpi_plugin_azuredevops_links")" "$links"
$Q "update glpi_profilerights set rights=15 where name='plugin_azuredevops_workitem' and profiles_id=4"
exit $fail
