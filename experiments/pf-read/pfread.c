/* Disposable FreeBSD 15.1 lab only. No rule changes or counter resets. */
#include <sys/param.h>
#include <sys/queue.h>
#include <net/if.h>
#include <netinet/in.h>
#include <arpa/inet.h>
#include <net/pfvar.h>
#include <libpfctl.h>
#include <err.h>
#include <pthread.h>
#include <time.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

#define OWN "external-nat"
static int selective, compact, parallel, timing;
struct stage_time {
    uint64_t elapsed, rule, pool;
};
struct profile {
    uint64_t pre, main, owned, flush;
    struct stage_time rdr, filter;
};

/* Each reader owns its PF session, output and counters. */
static _Thread_local struct pfctl_handle *pf;
static _Thread_local FILE *out;
static _Thread_local unsigned total;
static _Thread_local struct stage_time *active;

static uint64_t
now(void)
{
    struct timespec t;
    if (clock_gettime(CLOCK_MONOTONIC, &t))
        err(1, "clock");
    return (uint64_t)t.tv_sec * 1000000000 + t.tv_nsec;
}

/* Only the rule rows are positional. Pool member objects keep their keys. */
static const char *columns[] = {
    "nr", "ticket", "stage", "path", "call", "action", "family", "protocol", "device",
    "tag", "tagged", "label", "log", "logif", "labels", "relative", "wildcard",
    "quick", "direction", "ifnot", "tagNot", "proto", "flags", "flagset", "state",
    "rt", "ruleFlags", "natpass",
    "source", "sourceType", "sourceMask", "sourceNeg", "sourceIfFlags", "sourcePortOp",
    "sourcePort", "sourcePortEnd", "destination", "destinationType", "destinationMask",
    "destinationNeg", "destinationIfFlags", "destinationPortOp", "destinationPort",
    "destinationPortEnd", "rdrPool", "target", "targetPort", "targetPortEnd",
    "roundRobin", "natPool", "routePool"
};

static void
check(int error, const char *what)
{
    if (error)
        errx(1, "%s (%d)", what, error);
}

/* The lab fixtures use ASCII only. Don't emit invalid JSON for other bytes. */
static void
string(const char *s)
{
    putc('"', out);
    for (; *s; s++) {
        if ((unsigned char)*s < 32 || (unsigned char)*s > 126)
            errx(1, "unsupported character");
        if (*s == '"' || *s == '\\')
            putc('\\', out);
        putc(*s, out);
    }
    putc('"', out);
}

static void
field(const char *key, const char *s)
{
    if (compact)
        putc(',', out);
    else
        fprintf(out, ",\"%s\":", key);
    string(s);
}

static void
names(const char *path)
{
    uint32_t count = UINT32_MAX, after = UINT32_MAX;
    check(pfctl_get_rulesets(pf, path, &count), "rulesets");
    if (count > 4096)
        errx(1, "invalid anchor count");
    putc('[', out);
    for (uint32_t i = 0; i < count; i++) {
        struct pfioc_ruleset rs = {0};
        check(pfctl_get_ruleset(pf, path, i, &rs), "ruleset");
        if (!rs.name[0])
            errx(1, "missing anchor");
        if (i)
            putc(',', out);
        string(rs.name);
    }
    check(pfctl_get_rulesets(pf, path, &after), "recheck anchors");
    if (after != count)
        errx(1, "anchor count changed");
    putc(']', out);
}

static void
address(const struct pf_addr_wrap *a, int af)
{
    char buf[INET6_ADDRSTRLEN];
    static const struct pf_addr zero;
    if (a->type == PF_ADDR_DYNIFTL)
        return string(a->v.ifname);
    if (a->type == PF_ADDR_TABLE)
        return string(a->v.tblname);
    if (a->type != PF_ADDR_ADDRMASK)
        return string("unsupported");
    if (memcmp(&a->v.a.mask, &zero, sizeof(zero)) == 0 &&
        memcmp(&a->v.a.addr, &zero, sizeof(zero)) == 0)
        return string("any");
    if (!inet_ntop(af, &a->v.a.addr, buf, sizeof(buf)))
        errx(1, "invalid address family");
    string(buf);
}

static void
endpoint(const char *key, const struct pf_rule_addr *a, int af)
{
    char mask[INET6_ADDRSTRLEN] = "";
    if (a->addr.type == PF_ADDR_ADDRMASK && af &&
        !inet_ntop(af, &a->addr.v.a.mask, mask, sizeof(mask)))
        errx(1, "invalid mask");
    if (compact) {
        putc(',', out);
        address(&a->addr, af);
        fprintf(out, ",%u,\"%s\",%u,%u,%u,%u,%u", a->addr.type, mask, a->neg,
            a->addr.iflags, a->port_op, ntohs(a->port[0]), ntohs(a->port[1]));
        return;
    }
    fprintf(out, ",\"%s\":", key);
    address(&a->addr, af);
    fprintf(out, ",\"%sType\":%u,\"%sMask\":\"%s\",\"%sNeg\":%u,\"%sIfFlags\":%u,"
        "\"%sPortOp\":%u,\"%sPort\":%u,\"%sPortEnd\":%u",
        key, a->addr.type, key, mask, key, a->neg, key, a->addr.iflags,
        key, a->port_op, key, ntohs(a->port[0]), key, ntohs(a->port[1]));
}

/* GET_RULE does not supply a pool size. A pass rule can translate even
 * without port or pool options. Never infer empty from zero metadata. */
static int
needed(const struct pfctl_rule *r, unsigned stage, int which)
{
    if (!selective || (r->rule_flag & PFRULE_AFTO))
        return 1;
    if (which == PF_RT)
        return r->rt != 0;
    /* Classic nat/rdr/binat all store the target in the rdr pool. */
    if (which == PF_NAT && stage == r->action &&
        (stage == PF_NAT || stage == PF_RDR || stage == PF_BINAT))
        return 0;
    return 1;
}

static void
pool(const char *path, unsigned stage, unsigned ticket, const struct pfctl_rule *r,
    int which, const char *key)
{
    if (compact)
        putc(',', out);
    else
        fprintf(out, ",\"%s\":", key);
    if (!needed(r, stage, which)) {
        fputs("null", out);  /* Unobserved, distinct from an empty list. */
        return;
    }
    uint32_t count = UINT32_MAX;
    uint64_t start = active ? now() : 0;
    check(pfctl_get_addrs(pf, ticket, r->nr, stage, path, &count, which), "pool size");
    if (active)
        active->pool += now() - start;
    if (count > 1024)
        errx(1, "invalid address count");
    putc('[', out);
    struct pfioc_pooladdr pa = {0};
    for (uint32_t i = 0; i < count; i++) {
        memset(&pa, 0, sizeof(pa));
        pa.addr.addr.type = UINT8_MAX;
        start = active ? now() : 0;
        check(pfctl_get_addr(pf, ticket, r->nr, stage, path, i, &pa, which), "pool member");
        if (active)
            active->pool += now() - start;
        if (pa.addr.addr.type == UINT8_MAX)
            errx(1, "missing pool member");
        if (i)
            putc(',', out);
        int af = pa.af ? pa.af : r->af;
        char mask[INET6_ADDRSTRLEN] = "";
        if (pa.addr.addr.type == PF_ADDR_ADDRMASK && af &&
            !inet_ntop(af, &pa.addr.addr.v.a.mask, mask, sizeof(mask)))
            errx(1, "invalid pool mask");
        fprintf(out, "{\"type\":%u,\"address\":", pa.addr.addr.type);
        address(&pa.addr.addr, af);
        fprintf(out, ",\"mask\":\"%s\",\"device\":", mask);
        string(pa.addr.ifname);
        putc('}', out);
    }
    putc(']', out);
    if (which == PF_RDR) {
        fputs(compact ? "," : ",\"target\":", out);
        if (count == 1)
            address(&pa.addr.addr, pa.af ? pa.af : r->af);
        else
            string("");
        fprintf(out, compact ? ",%u,%u,%s" : ",\"targetPort\":%u,\"targetPortEnd\":%u,\"roundRobin\":%s",
            r->rdr.proxy_port[0], r->rdr.proxy_port[1],
            (r->rdr.opts & PF_POOL_TYPEMASK) == PF_POOL_ROUNDROBIN ? "true" : "false");
    }
}

static void
listing(const char *path, unsigned stage, const char *kind, unsigned depth)
{
    static const char *actions[] = {"pass", "block", "scrub", "noscrub", "nat",
        "nonat", "binat", "nobinat", "rdr", "nordr", "synproxy-drop", "defer", "match", "afrt", "rt"};
    struct pfctl_rules_info info = {UINT32_MAX, 0}, after = {UINT32_MAX, 0};
    check(pfctl_get_rules_info_h(pf, &info, stage, path), "list rules");
    if (info.nr > 16384 || depth > 12)
        errx(1, "invalid rule count or depth");
    for (uint32_t i = 0; i < info.nr; i++) {
        struct pfctl_rule r = {0};
        char call[MAXPATHLEN] = "";
        uint64_t start = active ? now() : 0;
        check(pfctl_get_rule_h(pf, i, info.ticket, path, stage, &r, call), "rule");
        if (active)
            active->rule += now() - start;
        /* An empty netlink reply can look like pass rule #0. */
        static const struct pfctl_rule empty;
        if (memcmp(&r, &empty, sizeof(r)) == 0 || r.nr != i ||
            r.action >= nitems(actions) || total >= 16384)
            errx(1, "invalid rule");
        if (total++)
            putc(',', out);
        fprintf(out, compact ? "[%u,%u" : "{\"nr\":%u,\"ticket\":%u", i, info.ticket);
        field("stage", kind);
        field("path", path);
        field("call", call);
        field("action", actions[r.action]);
        field("family", r.af == AF_INET ? "IPv4" : r.af == AF_INET6 ? "IPv6" : "any");
        field("protocol", r.proto == IPPROTO_TCP ? "TCP" : r.proto == IPPROTO_UDP ? "UDP" :
            !r.proto ? "any" : "other");
        field("device", r.ifname);
        field("tag", r.tagname);
        field("tagged", r.match_tagname);
        field("label", r.label[0]);
        fprintf(out, compact ? ",%u,%u,[" : ",\"log\":%u,\"logif\":%u,\"labels\":[", r.log, r.logif);
        for (unsigned j = 0; j < nitems(r.label) && r.label[j][0]; j++) {
            if (j)
                putc(',', out);
            string(r.label[j]);
        }
        putc(']', out);
        fprintf(out, compact ? ",%u,%s,%s,%u,%u,%u,%u,%u,%u,%u,%u,%u,%u" :
            ",\"relative\":%u,\"wildcard\":%s,\"quick\":%s,\"direction\":%u,"
            "\"ifnot\":%u,\"tagNot\":%u,\"proto\":%u,\"flags\":%u,\"flagset\":%u,"
            "\"state\":%u,\"rt\":%u,\"ruleFlags\":%u,\"natpass\":%u",
            r.anchor_relative, r.anchor_wildcard ? "true" : "false", r.quick ? "true" : "false",
            r.direction, r.ifnot, r.match_tag_not, r.proto, r.flags, r.flagset,
            r.keep_state, r.rt, r.rule_flag, r.natpass);
        endpoint("source", &r.src, r.af);
        endpoint("destination", &r.dst, r.af);
        pool(path, stage, info.ticket, &r, PF_RDR, "rdrPool");
        pool(path, stage, info.ticket, &r, PF_NAT, "natPool");
        pool(path, stage, info.ticket, &r, PF_RT, "routePool");
        putc(compact ? ']' : '}', out);
        /* Follow generated inline blocks only, never named peer plugins. */
        if (call[0] == '_' && call[1] && strspn(call + 1, "0123456789") == strlen(call + 1)) {
            char child[MAXPATHLEN];
            int len = snprintf(child, sizeof(child), "%s%s%s", path, *path ? "/" : "", call);
            if (len < 0 || (size_t)len >= sizeof(child))
                errx(1, "path too long");
            listing(child, stage, kind, depth + 1);
        }
    }
    check(pfctl_get_rules_info_h(pf, &after, stage, path), "recheck rules");
    if (info.ticket != after.ticket || info.nr != after.nr)
        errx(1, "rules changed");
}

static void
snapshot(const char *path)
{
    listing(path, PF_NAT, "nat", 0);
    listing(path, PF_RDR, "rdr", 0);
    listing(path, PF_BINAT, "binat", 0);
    listing(path, PF_SCRUB, "scrub", 0);
    listing(path, PF_PASS, "filter", 0);
}

static void
owned_stage(unsigned stage, const char *name, struct stage_time *cost)
{
    active = timing ? cost : NULL;
    uint64_t start = timing ? now() : 0;
    listing(OWN, stage, name, 0);
    if (timing)
        cost->elapsed = now() - start;
    active = NULL;
}

struct worker {
    char *rows;
    size_t len;
    unsigned count;
    struct stage_time *cost;
};

static void *
filter_worker(void *arg)
{
    struct worker *w = arg;
    pf = pfctl_open("/dev/pf");
    out = open_memstream(&w->rows, &w->len);
    if (!pf || !out)
        errx(1, "worker setup failed");
    owned_stage(PF_PASS, "filter", w->cost);
    w->count = total;
    pfctl_close(pf);
    if (ferror(out) || fclose(out))
        errx(1, "worker output failed");
    return NULL;
}

static void
owned_snapshot(struct profile *p)
{
    pthread_t thread;
    struct worker w = {.cost = &p->filter};
    listing(OWN, PF_NAT, "nat", 0);
    if (parallel)
        check(pthread_create(&thread, NULL, filter_worker, &w), "start filter");
    owned_stage(PF_RDR, "rdr", &p->rdr);
    listing(OWN, PF_BINAT, "binat", 0);
    listing(OWN, PF_SCRUB, "scrub", 0);
    if (!parallel) {
        owned_stage(PF_PASS, "filter", &p->filter);
        return;
    }
    check(pthread_join(thread, NULL), "join filter");
    if (w.count > 16384 - total || !!w.count != !!w.len)
        errx(1, "invalid merged rules");
    if (w.count) {
        if (total)
            putchar(',');
        if (fwrite(w.rows, 1, w.len, stdout) != w.len)
            errx(1, "merge failed");
        total += w.count;
    }
    free(w.rows);
}

static int
read_once(int full, struct profile *p)
{
    alarm(5);
    uint64_t start = timing ? now() : 0;
    out = stdout;
    total = 0;
    pf = pfctl_open("/dev/pf");
    if (!pf)
        errx(1, "PF unavailable");
    struct pfctl_status *status = pfctl_get_status_h(pf);
    if (!status || !status->running)
        errx(1, "PF not confirmed enabled");
    pfctl_free_status(status);
    printf("{\"enabled\":true,\"names\":");
    names("");
    printf(",\"children\":");
    if (full)
        names(OWN);
    else
        printf("[]");
    if (compact) {
        printf(",\"columns\":[");
        for (unsigned i = 0; i < nitems(columns); i++) {
            if (i)
                putchar(',');
            string(columns[i]);
        }
        putchar(']');
    }
    printf(",\"rules\":[");
    uint64_t root = timing ? now() : 0;
    snapshot("");
    uint64_t owned = timing ? now() : 0;
    if (full)
        owned_snapshot(p);
    uint64_t flush = timing ? now() : 0;
    puts("]}");
    pfctl_close(pf);
    if (fflush(stdout) || ferror(stdout))
        return 1;
    if (timing) {
        p->pre = root - start;
        p->main = owned - root;
        p->owned = flush - owned;
        p->flush = now() - flush;
    }
    return 0;
}

static void
report(const struct profile *p)
{
    printf("{\"pre_ns\":%ju,\"main_ns\":%ju,\"owned_ns\":%ju,"
        "\"rdr_ns\":%ju,\"filter_ns\":%ju,\"rdr_rule_ns\":%ju,\"rdr_pool_ns\":%ju,"
        "\"filter_rule_ns\":%ju,\"filter_pool_ns\":%ju,\"flush_ns\":%ju}",
        (uintmax_t)p->pre, (uintmax_t)p->main, (uintmax_t)p->owned,
        (uintmax_t)p->rdr.elapsed, (uintmax_t)p->filter.elapsed,
        (uintmax_t)p->rdr.rule, (uintmax_t)p->rdr.pool,
        (uintmax_t)p->filter.rule, (uintmax_t)p->filter.pool, (uintmax_t)p->flush);
}

int
main(int argc, char **argv)
{
    if ((argc != 2 && argc != 3) || !getenv("ENAT_DISPOSABLE_LAB") ||
        strcmp(getenv("ENAT_DISPOSABLE_LAB"), "1"))
        return 2;
    if (argc == 3) {
        timing = !strcmp(argv[2], "opt-time") || !strcmp(argv[2], "parallel-time");
        parallel = !strcmp(argv[2], "parallel") || !strcmp(argv[2], "parallel-time");
        compact = parallel || timing || !strcmp(argv[2], "opt");
        selective = compact || !strcmp(argv[2], "select");
        if (!selective)
            return 2;
    }
    struct profile first = {0}, second = {0};
    if (!timing && !parallel && !strcmp(argv[1], "main"))
        return read_once(0, &first);
    if (!timing && !strcmp(argv[1], "full"))
        return read_once(1, &first);
    if (strcmp(argv[1], "pair"))
        return 2;
    if (read_once(1, &first) || read_once(1, &second))
        return 1;
    if (timing) {
        putchar('[');
        report(&first);
        putchar(',');
        report(&second);
        puts("]");
    }
    return fflush(stdout) || ferror(stdout);
}
