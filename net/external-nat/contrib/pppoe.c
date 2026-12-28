/* Read-only netgraph observation for OPNsense's single-link mpd5 client. */
#include <sys/types.h>
#include <sys/socket.h>
#include <net/if.h>
#include <netgraph.h>
#include <netgraph/ng_iface.h>
#include <netgraph/ng_ppp.h>
#include <stdio.h>
#include <string.h>
#include "pppoe.h"

/* Oversized lists, stale replies and unsupported ABIs give no evidence. */
union reply {
    struct ng_mesg msg;
    unsigned char bytes[16384];
};

static int
query(int fd, uint32_t id, unsigned cookie, unsigned cmd, union reply *reply)
{
    char path[16];
    snprintf(path, sizeof(path), "[%x]:", id);
    int token = NgSendMsg(fd, id ? path : ".:", cookie, cmd, NULL, 0);
    if (token < 0)
        return -1;
    struct ng_mesg *msg = &reply->msg;
    int n = NgRecvMsg(fd, msg, sizeof(*reply), NULL);
    if (n < (int)sizeof(*msg) || n > (int)sizeof(*reply) ||
        msg->header.version != NG_VERSION || msg->header.flags != NGF_RESP ||
        msg->header.token != (unsigned)token || msg->header.typecookie != cookie ||
        msg->header.cmd != cmd || msg->header.arglen != n - sizeof(*msg))
        return -1;
    return (int)msg->header.arglen;
}

/* mpd renames the OS interface, not necessarily its ng_iface node. */
static uint32_t
find_iface(int fd, const char *dev, uint32_t index)
{
    union reply nodes, reply;
    int len = query(fd, 0, NGM_GENERIC_COOKIE, NGM_LISTNODES, &nodes);
    const struct namelist *list = (const void *)nodes.msg.data;
    if (len < (int)sizeof(*list) ||
        list->numnames > (len - sizeof(*list)) / sizeof(struct nodeinfo))
        return 0;
    for (uint32_t i = 0; i < list->numnames; i++) {
        const struct nodeinfo *node = &list->nodeinfo[i];
        if (strncmp(node->type, NG_IFACE_NODE_TYPE, NG_TYPESIZ))
            continue;
        uint32_t found;
        if (!node->id || query(fd, node->id, NGM_IFACE_COOKIE, NGM_IFACE_GET_IFINDEX,
                               &reply) != sizeof(found))
            return 0;
        memcpy(&found, reply.msg.data, sizeof(found));
        if (found == index) {
            if (query(fd, node->id, NGM_IFACE_COOKIE, NGM_IFACE_GET_IFNAME, &reply) != IFNAMSIZ ||
                strncmp(reply.msg.data, dev, IFNAMSIZ))
                return 0;
            return node->id;
        }
    }
    return 0;
}

static const struct hooklist *
hooks(int fd, uint32_t id, const char *type, union reply *reply)
{
    if (!id)
        return NULL;
    int len = query(fd, id, NGM_GENERIC_COOKIE, NGM_LISTHOOKS, reply);
    const struct hooklist *list = (const void *)reply->msg.data;
    if (len < (int)sizeof(*list) || list->nodeinfo.id != id ||
        strncmp(list->nodeinfo.type, type, NG_TYPESIZ) ||
        list->nodeinfo.hooks > (len - sizeof(*list)) / sizeof(struct linkinfo))
        return NULL;
    return list;
}

/* Return zero for an absent hook and -1 for an unexpected peer. */
static int64_t
peer(const struct hooklist *list, const char *local, const char *type, const char *remote)
{
    for (uint32_t i = 0; i < list->nodeinfo.hooks; i++) {
        const struct linkinfo *link = &list->link[i];
        if (strncmp(link->ourhook, local, NG_HOOKSIZ))
            continue;
        if (!link->nodeinfo.id || strncmp(link->nodeinfo.type, type, NG_TYPESIZ) ||
            (remote && strncmp(link->peerhook, remote, NG_HOOKSIZ)))
            return -1;
        return link->nodeinfo.id;
    }
    return 0;
}

int
pppoe_sample(int fd, const char *dev, uint32_t index, struct pppoe_session *s)
{
    union reply reply;
    s->iface = find_iface(fd, dev, index);
    const struct hooklist *list = hooks(fd, s->iface, "iface", &reply);
    int64_t id;
    if (!list || (id = peer(list, "inet", "tcpmss", "out")) <= 0)
        return 0;
    s->mss = id;
    int64_t v6_ppp = peer(list, "inet6", "ppp", "ipv6");

    /* mpd 5.9 IfaceNgIpInit/Shutdown create and destroy this node per
     * IPCP epoch. The static bundle, tee and PPPoE hook alone can survive
     * redial. No tcpmssfix, no proof (including IPv6-only sessions). */
    list = hooks(fd, s->mss, "tcpmss", &reply);
    if (!list || peer(list, "out", "iface", "inet") != s->iface ||
        (id = peer(list, "in", "ppp", "inet")) <= 0)
        return 0;
    s->ppp = id;
    list = hooks(fd, s->ppp, "ppp", &reply);
    /* A static ng_ppp node can outlive mpd's control socket. */
    if (!list || peer(list, "inet", "tcpmss", "in") != s->mss ||
        peer(list, "bypass", "socket", NULL) <= 0 ||
        (id = peer(list, "link0", "tee", "right")) <= 0)
        return 0;
    s->tee = id;
    int64_t v6_iface = peer(list, "ipv6", "iface", "inet6");
    const struct ng_ppp_node_conf *conf = (const void *)reply.msg.data;
    if (query(fd, s->ppp, NGM_PPP_COOKIE, NGM_PPP_GET_CONFIG, &reply) != sizeof(*conf) ||
        conf->bund.enableMultilink || conf->bund.enableIP != 1 || conf->links[0].enableLink != 1)
        return 0;
    for (unsigned i = 1; i < NG_PPP_MAX_LINKS; i++)
        if (conf->links[i].enableLink)
            return 0;
    s->ipv6 = -1;
    if (conf->bund.enableIPv6 == 1 && v6_ppp == s->ppp && v6_iface == s->iface)
        s->ipv6 = 1;
    else if (!conf->bund.enableIPv6 && !v6_ppp && !v6_iface)
        s->ipv6 = 0;

    list = hooks(fd, s->tee, "tee", &reply);
    if (!list || peer(list, "right", "ppp", "link0") != s->ppp ||
        (id = peer(list, "left", "pppoe", NULL)) <= 0)
        return 0;
    s->pppoe = id;
    return 1;
}

int
pppoe_same(const struct pppoe_session *a, const struct pppoe_session *b)
{
    return a->iface == b->iface && a->ppp == b->ppp && a->tee == b->tee &&
           a->pppoe == b->pppoe && a->mss == b->mss;
}
