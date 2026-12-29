# Changelog

All notable changes to `perfbase/yii2` will be documented in this file.

## 1.4.0 (2026-12-29)

- New command `yii perfbase/show` prints what a trace holds without sending it.
- Requires `perfbase/php-sdk` 1.11 and follows its default flags: the list of running programs is no longer captured unless you add `TrackProcessList`, and the new flag `TrackHost` (a description of the server) is on.
- Traces can be kept and sent in bulk: set `sending.mode` to `database` or `file`. `sync` stays the default and works as before.
- New commands `yii perfbase/sync` and `yii perfbase/clear`, and a migration for the `database` mode.
