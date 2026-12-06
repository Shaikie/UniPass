# Architecture
Laravel 12 modular monolith, Inertia React, MySQL 8 and Redis. Tenant context is request-scoped and fails closed. Organization membership must be verified before activation; hierarchy does not imply permission inheritance. No tenant-owned bulk writes without explicit scoped service validation. This initial increment does not yet wire membership middleware or complete RBAC.
