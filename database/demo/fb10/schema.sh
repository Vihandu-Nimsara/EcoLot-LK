# Sourced by the MySQL image on first initialization. Keep this file non-executable.
test "$MYSQL_DATABASE" = ecolot_test_fb10 || exit 1
sed 's/`ecolot_lk`/`ecolot_test_fb10`/g' /demo-source/schema.sql | docker_process_sql
for table in tokens sms_outbox; do
    docker_process_sql --database=ecolot_test_fb10 < "/demo-source/migrations/20261122_staff_activation_${table}.sql"
done
sed -n '/^INSERT INTO `postal_code_areas`/,/^-- 5\. Demo identities/p' /demo-source/seed.sql | docker_process_sql --database=ecolot_test_fb10
