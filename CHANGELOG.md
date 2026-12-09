# Changelog

All notable changes to `sailantis/laravel-volucer` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Version numbers follow `sailantis/volucer-worker`, and `dev-main` is aliased to
`0.8.x-dev` to match.

## [0.6.0] - 2026-12-09

### Added

- **gRPC support.** The same worker serves HTTP and gRPC, identifying gRPC calls by content type.
  Register services in `grpc-services.php`. The adapter resolves handlers through Laravel's
  container and delegates calls to `sailantis/volucer-worker`'s `ServiceDispatcher`, which removes
  message framing, parses requests into the method's `protoc`-generated request class, and frames
  replies.
- gRPC calls use the same per-request state reset as HTTP requests, including scoped bindings,
  resolved facades, the `request` binding, and superglobals. Handlers run within the booted
  application.
- `Volucer\Grpc\ServiceDispatcher` is registered as a container singleton. Applications can use it
  to register services from a provider or load them from `grpc-services.php`.

### Changed

- Requires `sailantis/volucer-worker` `^0.7` for the dispatcher and shared registration loader.
  Use `dev-main` until that release is tagged.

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
