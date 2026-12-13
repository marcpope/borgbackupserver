<?php
/**
 * A default storage location for installs that never got one, with their
 * unassigned local repositories assigned to it (#590). The scheduler runs the
 * same check, which also covers a fresh Docker install: there storage_path is
 * written after the migrations have run.
 */

\BBS\Services\StorageLocationService::ensureDefault();
