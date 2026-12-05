# PostGIS 3.5 on Postgres 17, plus pgvector, to match Laravel Cloud Serverless Postgres 17.
# The base image is Debian 11, whose PostgreSQL packages moved to apt-archive.postgresql.org.
FROM postgis/postgis:17-3.5

RUN sed -i 's#http://apt.postgresql.org/#http://apt-archive.postgresql.org/#' /etc/apt/sources.list.d/pgdg.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends postgresql-17-pgvector \
    && rm -rf /var/lib/apt/lists/*
