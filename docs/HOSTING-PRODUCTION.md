# Production Hosting

For the 333 membership release on a DigitalOcean VPS, use [DEPLOY-DIGITALOCEAN.md](DEPLOY-DIGITALOCEAN.md). It includes the required private-image conversion and approval gate. Product images always use persistent private storage; never publish the product directory or serve it from a public bucket.

For real traffic: MySQL, Redis, persistent private storage, queue worker, HTTPS.
**Local setup:** [README.md](../README.md). **Render demo:** [HOSTING-RENDER.md](HOSTING-RENDER.md).

## Architecture

| Service | Role |
|---------|------|
| Web | Laravel Docker app, health `/up` |
| Worker | `php artisan queue:work redis` |
| MySQL | Primary database |
| Redis | Sessions, cache, queues (`REDIS_URL`, not REST token) |
| Persistent private volume | `private` disk for product photos, membership receipts, and order proofs |
| Pusher | `BROADCAST_CONNECTION=pusher` |

Keep app, DB, and Redis in the same region.

## Pre-deploy

- [ ] Production-only `APP_KEY`, DB, Redis, Pusher credentials
- [ ] `APP_DEBUG=false`, `APP_DEMO_MODE=false`
- [ ] `SESSION_SECURE_COOKIE=true` on HTTPS domain
- [ ] DB backups defined
- [ ] `VITE_*` set before image build

## Deploy flow

1. Set env vars in the platform (see `.env.example` + production overrides).
2. Deploy web + worker images.
3. `php artisan migrate --force` (no demo seeders).
4. Smoke test: `/up`, login, cart, checkout, proof upload, admin verify, Pusher badge, queue draining.

## Smoke test

- [ ] `/up` → 200
- [ ] Login / logout
- [ ] Verified membership, checkout + private proof upload
- [ ] Admin payment verify + realtime notification
- [ ] Worker processes jobs (no growing backlog)

## Rollback

1. Keep maintenance mode and legacy public-image blocks active. Prefer a fix-forward release for the initial membership rollout.
2. Use a tested membership-aware prior release; do not automatically roll back membership/snapshot migrations or restore a backup over intervening orders.
3. Follow the full DigitalOcean rollback guidance and re-run guest/member/admin smoke tests.

## Related

- [UPSTASH-PUSHER.md](UPSTASH-PUSHER.md) — Redis + Pusher on Render
