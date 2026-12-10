# DMARCConsole scheduled backend jobs (container local time; UTC by default).
# These are the same five jobs a regular install puts in the owner's
# crontab — see the Installation guide. They run as root inside the
# container, the tree owner equivalent here.
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

*/30 * * * * root cd /var/www/html/backend && php fetch_reports.php >> /var/www/html/logs/fetch_reports.log 2>&1
0 8 * * * root cd /var/www/html/backend && php summary_report.php --all --period=last1day --frequency=daily >> /var/www/html/logs/summary_reports.log 2>&1
0 8 * * 1 root cd /var/www/html/backend && php summary_report.php --all --period=last7days --frequency=weekly >> /var/www/html/logs/summary_reports.log 2>&1
0 2 * * * root cd /var/www/html/backend && php cleanup_reports.php >> /var/www/html/logs/cleanup_reports.log 2>&1
0 3 * * * root cd /var/www/html && php backend/update_geoip_databases.php --quiet >> /var/www/html/logs/geoip.log 2>&1
