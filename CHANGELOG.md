# Changelog

All notable changes to `nightwatch-database` will be documented in this file.

## v0.1.0 - 2026-12-27

First release.

- Stores everything Laravel Nightwatch captures in your own database, without the Nightwatch agent
- Uses SQLite by default, and works with MySQL and Postgres
- Adds the `nightwatch-database:import` and `nightwatch-database:prune` commands, with a retention period per record type
- Includes a Laravel Boost skill that teaches AI agents to query the data
