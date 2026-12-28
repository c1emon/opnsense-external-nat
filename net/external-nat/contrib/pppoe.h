#ifndef EXTERNAL_NAT_PPPOE_H
#define EXTERNAL_NAT_PPPOE_H

#include <stdint.h>

struct pppoe_session {
    uint32_t iface, ppp, tee, pppoe, mss;
    int ipv6; /* 1 negotiated, 0 absent, -1 inconsistent */
};

int pppoe_sample(int, const char *, uint32_t, struct pppoe_session *);
int pppoe_same(const struct pppoe_session *, const struct pppoe_session *);

#endif
