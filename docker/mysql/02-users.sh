#!/bin/bash
# The database accounts, with their passwords from the environment. Runs once, on an empty data
# volume; the image sources this file, so its helper functions are available.

docker_process_sql <<-SQL
	CREATE USER IF NOT EXISTS 'powerdns'@'%' IDENTIFIED BY '${POWERDNS_DB_PASSWORD:?}';
	GRANT ALL PRIVILEGES ON \`powerdns\`.* TO 'powerdns'@'%';

	-- Read-only, for the statistics of the panel.
	CREATE USER IF NOT EXISTS 'powerdns_ro'@'%' IDENTIFIED BY '${POWERDNS_RO_PASSWORD:?}';
	GRANT SELECT ON \`powerdns\`.* TO 'powerdns_ro'@'%';

	CREATE USER IF NOT EXISTS 'nimisto_panel'@'%' IDENTIFIED BY '${PANEL_DB_PASSWORD:?}';
	GRANT ALL PRIVILEGES ON \`nimisto_panel\`.* TO 'nimisto_panel'@'%';
SQL
