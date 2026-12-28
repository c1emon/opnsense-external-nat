/* Offline binary reply fixtures. Build with matching FreeBSD netgraph
 * headers and contrib/pppoe.c only. No libnetgraph or control socket. */
#include <sys/types.h>
#include <sys/socket.h>
#include <net/if.h>
#include <netgraph.h>
#include <netgraph/ng_iface.h>
#include <netgraph/ng_ppp.h>
#include <assert.h>
#include <stdio.h>
#include <string.h>
#include "../../net/external-nat/contrib/pppoe.h"

static enum {
    NORMAL, NO_MSS, MISSING_TEE, NO_CONTROL, NO_IPCP, MULTILINK, OTHER_LINK, OTHER_BUNDLE,
    TRUNCATED, WRONG_TOKEN, NO_REPLY, NO_IPV6, V6_MISMATCH, V6_WRONG_IFACE
} fault;
static unsigned mss = 50, target, cookie, command;

int
NgSendMsg(int fd, const char *path, int type, int cmd, const void *args, size_t size)
{
    assert(fd == 7 && !args && !size);
    target = 0;
    if (strcmp(path, ".:"))
        assert(sscanf(path, "[%x]:", &target) == 1);
    cookie = type;
    command = cmd;
    return 42;
}

static void
add(struct hooklist *list, const char *our, const char *remote, const char *type, unsigned id)
{
    struct linkinfo *link = &list->link[list->nodeinfo.hooks++];
    strcpy(link->ourhook, our);
    strcpy(link->peerhook, remote);
    strcpy(link->nodeinfo.type, type);
    link->nodeinfo.id = id;
}

static unsigned
payload(void *data)
{
    if (cookie == NGM_GENERIC_COOKIE && !target && command == NGM_LISTNODES) {
        struct namelist *list = data;
        list->numnames = 1;
        strcpy(list->nodeinfo[0].type, "iface");
        strcpy(list->nodeinfo[0].name, "ng3");
        list->nodeinfo[0].id = 10;
        return sizeof(*list) + sizeof(struct nodeinfo);
    }
    if (cookie == NGM_IFACE_COOKIE && target == 10) {
        if (command == NGM_IFACE_GET_IFINDEX) {
            *(uint32_t *)data = 8;
            return sizeof(uint32_t);
        }
        assert(command == NGM_IFACE_GET_IFNAME);
        strcpy(data, "pppoe0");
        return IFNAMSIZ;
    }
    if (cookie == NGM_PPP_COOKIE && target == 20 && command == NGM_PPP_GET_CONFIG) {
        struct ng_ppp_node_conf *conf = data;
        conf->bund.enableIP = fault != NO_IPCP;
        conf->bund.enableIPv6 = fault != NO_IPV6 && fault != V6_MISMATCH;
        conf->bund.enableMultilink = fault == MULTILINK;
        conf->links[0].enableLink = 1;
        conf->links[1].enableLink = fault == OTHER_LINK;
        return sizeof(*conf);
    }
    assert(cookie == NGM_GENERIC_COOKIE && command == NGM_LISTHOOKS);
    struct hooklist *list = data;
    list->nodeinfo.id = target;
    if (target == 10) {
        strcpy(list->nodeinfo.type, "iface");
        if (fault != NO_MSS)
            add(list, "inet", "out", "tcpmss", mss);
        if (fault != NO_IPV6)
            add(list, "inet6", "ipv6", "ppp", 20);
    } else if (target == mss) {
        strcpy(list->nodeinfo.type, "tcpmss");
        add(list, "out", "inet", "iface", 10);
        add(list, "in", "inet", "ppp", 20);
    } else if (target == 20) {
        strcpy(list->nodeinfo.type, "ppp");
        add(list, "inet", "in", "tcpmss", fault == OTHER_BUNDLE ? 99 : mss);
        if (fault != NO_CONTROL)
            add(list, "bypass", "b0", "socket", 60);
        if (fault != MISSING_TEE)
            add(list, "link0", "right", "tee", 30);
        if (fault != NO_IPV6)
            add(list, "ipv6", "inet6", "iface", fault == V6_WRONG_IFACE ? 99 : 10);
    } else {
        assert(target == 30);
        strcpy(list->nodeinfo.type, "tee");
        add(list, "right", "link0", "ppp", 20);
        add(list, "left", "mpd123-0", "pppoe", 40);
    }
    return sizeof(*list) + list->nodeinfo.hooks * sizeof(struct linkinfo);
}

int
NgRecvMsg(int fd, struct ng_mesg *msg, size_t size, char *path)
{
    assert(fd == 7 && size >= 2048 && !path);
    if (fault == NO_REPLY)
        return -1;
    memset(msg, 0, size);
    msg->header.version = NG_VERSION;
    msg->header.flags = NGF_RESP;
    msg->header.token = fault == WRONG_TOKEN ? 41 : 42;
    msg->header.typecookie = cookie;
    msg->header.cmd = command;
    msg->header.arglen = payload(msg->data);
    return sizeof(*msg) + msg->header.arglen - (fault == TRUNCATED);
}

int
main(void)
{
    struct pppoe_session a, b;
    assert(pppoe_sample(7, "pppoe0", 8, &a) && a.ipv6 == 1);
    assert(a.iface == 10 && a.ppp == 20 && a.tee == 30 && a.pppoe == 40 && a.mss == 50);
    assert(pppoe_sample(7, "pppoe0", 8, &b) && pppoe_same(&a, &b));
    mss++; /* Redial with the same device, ifindex, bundle, tee and PPPoE node. */
    assert(pppoe_sample(7, "pppoe0", 8, &b) && !pppoe_same(&a, &b));
    assert(!pppoe_sample(7, "pppoe1", 8, &b));
    assert(!pppoe_sample(7, "pppoe0", 9, &b));
    for (fault = NO_MSS; fault <= NO_REPLY; fault++)
        assert(!pppoe_sample(7, "pppoe0", 8, &b));
    for (fault = NO_IPV6; fault <= V6_WRONG_IFACE; fault++)
        assert(pppoe_sample(7, "pppoe0", 8, &b) && b.ipv6 == (fault == NO_IPV6 ? 0 : -1));
    puts("PPPoE netgraph reply fixtures passed");
    return 0;
}
