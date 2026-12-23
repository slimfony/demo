-- The role the services log in as. It is not the owner of the tables and not a superuser: it reads and writes rows (init.sql).
-- The superuser loses its password: nobody can log in as `postgres` over the network, only from inside the container.
\set password `cat /secrets/db_password`
CREATE ROLE demo LOGIN PASSWORD :'password';
ALTER ROLE postgres PASSWORD NULL;
