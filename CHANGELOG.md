# Changelog

All notable changes to `sailantis/laravel-volucer` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Version numbers follow `sailantis/volucer-worker`, and `dev-main` is aliased to
`0.4.x-dev` to match.

## [Unreleased]

## [0.5.0] - 2026-12-02

No code changes. This release tracks `sailantis/volucer-worker` 0.5.0 and widens the worker requirement to `^0.5`.

## [0.4.2] - 2026-11-16

First tagged release.

### Added

- A service provider and worker runner that serve Laravel requests from a persistent
  volucer worker, reusing the booted kernel, container and router across requests.
- Per-request reset of the state a long-lived process would otherwise leak: scoped
  bindings, resolved facades, the `request` binding, terminable middleware, and the PHP
  superglobals.
- Multipart uploads, so a worker request reaches `$request->files()`.
- Requires `sailantis/volucer-worker` `^0.4.2`.
