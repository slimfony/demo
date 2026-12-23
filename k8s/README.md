# Kubernetes

Manifests for the four application workloads (the web server, the identity provider, the outbox relay and the importers), with probes, a security context, autoscaling, disruption budgets and network policies. PostgreSQL, PgBouncer, NATS and Prometheus are not part of them: run those the way your cluster runs infrastructure (an operator or a managed service), and point `config.yaml` at them.

| File | What |
| --- | --- |
| `config.yaml` | settings, network policies, the ingress |
| `web.yaml` | the API and the page: 3 pods, probes (`/readyz` for startup and readiness, `/healthz` for liveness), CPU autoscaling, a disruption budget |
| `workers.yaml` | the relay (2 pods), the importers (4 pods, autoscaled) and the generator (1 pod, serves the runs the page asks for) |
| `idp.yaml` | the demo identity provider (leave it out when you have a real issuer) |

All containers run as a non-root user, with a read-only root file system, no capabilities and the runtime's default seccomp profile.

## What you need first

1. **The image**, built from the `Dockerfile` and pushed to your registry (the tag in `kustomization.yaml` is `2.0.4`):

   ```bash
   docker build --target runtime -t registry.example.com/slimfony-demo:2.0.4 .
   docker push registry.example.com/slimfony-demo:2.0.4
   ```

2. **PostgreSQL behind PgBouncer** (transaction pooling), with a database `demo` and a login role `demo` that is neither a superuser nor the owner of the tables. As the administrator, in this order (`init.sql` lets the role use the tables that are created after it, and sets its timeouts):

   ```bash
   kubectl exec -i <postgres-pod> -- psql -U postgres -d demo < docker/postgres/init.sql
   kubectl exec -i <postgres-pod> -- psql -U postgres -d demo < docker/postgres/20-schema.sql
   kubectl exec -i <postgres-pod> -- psql -U postgres -d demo < docker/postgres/30-import.sql
   ```

3. **NATS with JetStream** (the streams are created by the services).
4. **Secrets**, as files the services read through their `*_FILE` settings:

   ```bash
   kubectl create namespace slimfony-demo
   kubectl -n slimfony-demo create secret generic demo-secrets \
     --from-literal=db_password="$(openssl rand -base64 30 | tr -d '=+/')" \
     --from-literal=metrics_token="$(openssl rand -base64 30 | tr -d '=+/')" \
     --from-literal=mercure_key="$(openssl rand -base64 48 | tr -d '=+/')"
   ```

   The database password must match the one PostgreSQL and PgBouncer use for the role `demo`. The Mercure key must be the same for every pod that publishes (relay, importers) and for the web pods, which hold the hub.

## Install

```bash
kubectl apply -k k8s
# the web pods trust the demo identity provider's CA: copy it from the identity provider once it is up
kubectl -n slimfony-demo rollout status deploy/idp
kubectl -n slimfony-demo exec deploy/idp -- cat /data/caddy/pki/authorities/local/root.crt > root.crt
kubectl -n slimfony-demo create secret generic idp-ca --from-file=root.crt
kubectl -n slimfony-demo rollout restart deploy/web
```

With a real issuer there is no private CA: leave out `idp.yaml` and the `idp-ca` volume of `web.yaml`, and set `JWKS_URI`, `JWT_ISSUER` and `JWT_AUDIENCE`.

## Things to know

- **Do not open it to the internet.** Anybody who reaches the page gets a token (`/api/demo-token`), rotates the signing key and starts import and load runs; that is the demo. The ingress lets private addresses in only (`whitelist-source-range` in `config.yaml`): set your own range, and make sure that the ingress controller sees the real client address (`externalTrafficPolicy: Local`, or the proxy protocol). Behind a load balancer that replaces it with the address of a node, which is a private one, the rule lets everybody in.
- The live events reach only a part of the browsers: every web pod has its own Mercure hub (`transport local`), and an event is published to one of them. The page also reads the state of an import from the database, so its numbers are right, only the instant updates are missing. For all of them, run one hub in a pod of its own and send the path `/.well-known/mercure` and `MERCURE_URL` there.
- `/metrics` of the web pods answers through the ingress too, to whoever has the token. Prometheus reads the pods directly, so block the path at the ingress if your controller can.
- The chaos switches are off (`CHAOS_ENABLED: "false"`); the page's chaos buttons then answer that they are turned off.
- The web pods have `max_requests` and worker limits from the image (`docker/Caddyfile`); resize the CPU request together with the number of PHP workers.
- Scale the importers on the queue, not on CPU, when you can: with [KEDA](https://keda.sh), scale on the number of pending messages of the NATS consumer `importers`.
- The identity provider keeps its signing key in the memory of one pod, so it runs as a single replica. A restart creates a new signing key, which the web pods pick up by themselves.
- The identity provider's CA lives in an `emptyDir` (`/data`). A restarted idp pod (a new node, a rollout, a crash) makes a new CA, so the `idp-ca` Secret you copied at install time no longer matches: the web pods and the generator refuse the new certificate until you repeat the three commands that copy `root.crt` into the Secret and restart `deploy/web` (and the generator). It is not automatic. A real issuer has no such CA.
- `TRUSTED_PROXIES` in `config.yaml` is an example range: set it to the address range of your ingress controller, or the client IPs (and so the sandbox's rate limit) will be wrong.
