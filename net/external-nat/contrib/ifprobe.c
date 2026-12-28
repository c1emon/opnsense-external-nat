/* One JSON line per observation. Discard all output on a nonzero exit. */
#include <sys/types.h>
#include <sys/socket.h>
#include <sys/ioctl.h>
#include <sys/sysctl.h>
#include <sys/time.h>
#include <net/if.h>
#include <net/if_dl.h>
#include <net/if_types.h>
#include <netgraph/ng_socket.h>
#include <netinet/in.h>
#include <netinet6/in6_var.h>
#include <netinet6/nd6.h>
#include <arpa/inet.h>
#include <ifaddrs.h>
#include <inttypes.h>
#include <stddef.h>
#include <stdio.h>
#include <string.h>
#include <time.h>
#include <unistd.h>
#include "pppoe.h"

static const char *
boolean(int value)
{
    return value ? "true" : "false";
}

/* Route sockets may omit trailing zero octets in a netmask. */
static int
prefix(const struct sockaddr *sa, int family)
{
    size_t offset = family == AF_INET ? offsetof(struct sockaddr_in, sin_addr)
                                     : offsetof(struct sockaddr_in6, sin6_addr);
    size_t width = family == AF_INET ? 4 : 16;
    if (!sa || sa->sa_len < offset || (sa->sa_family != family && sa->sa_family != AF_UNSPEC))
        return -1;
    const unsigned char *mask = (const unsigned char *)sa + offset;
    int count = 0, zero = 0;
    for (size_t i = 0; i < width && i + offset < sa->sa_len; i++) {
        for (unsigned bit = 128; bit; bit >>= 1) {
            if (!(mask[i] & bit))
                zero = 1;
            else if (zero)
                return -1;
            else
                count++;
        }
    }
    return count;
}

/* -1 means explicitly infinite. Finite deadlines use the kernel's monotonic clock. */
static intmax_t
deadline(uint32_t duration, time_t expires)
{
    if (duration == ND6_INFINITE_LIFETIME)
        return -1;
    return expires < 0 ? -2 : expires; /* invalid, never an infinite grant */
}

static void
address(int fd, const struct ifaddrs *ifa, int family)
{
    char ip[INET6_ADDRSTRLEN];
    const struct sockaddr *sa = ifa->ifa_addr;
    const struct sockaddr_in6 *v6 = (const struct sockaddr_in6 *)sa;
    int length = prefix(ifa->ifa_netmask, family);
    if (length < 0 || sa->sa_len < (family == AF_INET ? sizeof(struct sockaddr_in) : sizeof(*v6))) {
        printf("null");
        return;
    }
    const void *src = family == AF_INET ? (const void *)&((const struct sockaddr_in *)sa)->sin_addr
                                        : (const void *)&v6->sin6_addr;
    if (!inet_ntop(family, src, ip, sizeof(ip))) {
        printf("null");
        return;
    }
    printf("{\"address\":\"%s\",\"prefixLength\":%d", ip, length);
    if (family == AF_INET6) {
        struct in6_ifreq flags = {0}, life = {0};
        strlcpy(flags.ifr_name, ifa->ifa_name, sizeof(flags.ifr_name));
        flags.ifr_addr = *v6;  /* retain link-local scope */
        life = flags;
        if (fd >= 0 && ioctl(fd, SIOCGIFAFLAG_IN6, &flags) == 0 &&
            ioctl(fd, SIOCGIFALIFETIME_IN6, &life) == 0) {
            unsigned f = flags.ifr_ifru.ifru_flags6;
            const struct in6_addrlifetime *lt = &life.ifr_ifru.ifru_lifetime;
            printf(",\"flags\":{\"temporary\":%s,\"deprecated\":%s,\"tentative\":%s,"
                   "\"duplicated\":%s,\"detached\":%s,\"anycast\":%s},"
                   "\"preferredUntil\":%jd,\"validUntil\":%jd",
                   boolean(f & IN6_IFF_TEMPORARY), boolean(f & IN6_IFF_DEPRECATED),
                   boolean(f & IN6_IFF_TENTATIVE), boolean(f & IN6_IFF_DUPLICATED),
                   boolean(f & IN6_IFF_DETACHED), boolean(f & IN6_IFF_ANYCAST),
                   deadline(lt->ia6t_pltime, lt->ia6t_preferred),
                   deadline(lt->ia6t_vltime, lt->ia6t_expire));
        } else {
            /* Keep the enumerated address, never substitute zero flags or expiry. */
            printf(",\"flags\":null,\"preferredUntil\":null,\"validUntil\":null");
        }
    }
    putchar('}');
}

static int
observe(const char *dev)
{
    int local = !strcmp(dev, "--local");
    unsigned index = local ? 0 : if_nametoindex(dev);
    if (!index && !local)
        return 1;
    /* Bracket getifaddrs with independent per-session observations. Do
     * not ask libnetgraph to load a kernel module if it is unavailable. */
    int ppp = !strncmp(dev, "pppoe", 5) && dev[5] &&
              strspn(dev + 5, "0123456789") == strlen(dev + 5);
    int cs = ppp ? socket(AF_NETGRAPH, SOCK_DGRAM, NG_CONTROL) : -1;
    /* libnetgraph can poll for a reply inside NgSendMsg, before recv().
     * Bound the whole query even when this helper is invoked directly. */
    if (cs >= 0)
        alarm(1);
    struct timeval timeout = {.tv_usec = 200000};
    struct pppoe_session first, last;
    int sampled = cs >= 0 && !setsockopt(cs, SOL_SOCKET, SO_RCVTIMEO, &timeout, sizeof(timeout)) &&
                  pppoe_sample(cs, dev, index, &first);
    struct ifaddrs *head;
    if (getifaddrs(&head) != 0)
        return 1;
    if (local) {
        int count = 0;
        putchar('[');
        for (const struct ifaddrs *i = head; i; i = i->ifa_next) {
            const struct sockaddr *sa = i->ifa_addr;
            if (!sa || (sa->sa_family != AF_INET && sa->sa_family != AF_INET6))
                continue;
            char ip[INET6_ADDRSTRLEN];
            int v4 = sa->sa_family == AF_INET;
            if (sa->sa_len < (v4 ? sizeof(struct sockaddr_in) : sizeof(struct sockaddr_in6)))
                return 1;
            const void *src = v4 ? (const void *)&((const struct sockaddr_in *)sa)->sin_addr
                                 : (const void *)&((const struct sockaddr_in6 *)sa)->sin6_addr;
            if (!inet_ntop(sa->sa_family, src, ip, sizeof(ip)))
                return 1;
            printf("%s\"%s\"", count++ ? "," : "", ip);
        }
        freeifaddrs(head);
        puts("]");
        return !count || fflush(stdout) || ferror(stdout);
    }
    const struct ifaddrs *link = NULL;
    for (const struct ifaddrs *i = head; i; i = i->ifa_next) {
        if (!strcmp(i->ifa_name, dev) && i->ifa_addr && i->ifa_addr->sa_family == AF_LINK) {
            if (link || ((const struct sockaddr_dl *)i->ifa_addr)->sdl_index != index)
                return 1;
            link = i;
        }
    }
    if (!link || !link->ifa_data)
        return 1;
    const struct if_data *data = link->ifa_data;
    const char *state = "Unknown";
    if (!(link->ifa_flags & IFF_UP) || data->ifi_link_state == LINK_STATE_DOWN)
        state = "Down";
    else if ((link->ifa_flags & IFF_RUNNING) && data->ifi_link_state == LINK_STATE_UP &&
             data->ifi_type == IFT_ETHER)
        state = "Up";

    int point = ppp && data->ifi_type == IFT_PROPVIRTUAL && (link->ifa_flags & IFF_POINTOPOINT);
    int down = !strcmp(state, "Down");
    int active = point && !down && (link->ifa_flags & IFF_RUNNING) && sampled &&
                 pppoe_sample(cs, dev, index, &last) && pppoe_same(&first, &last);
    if (cs >= 0) {
        alarm(0);
        close(cs);
    }
    struct timeval boot;
    size_t size = sizeof(boot);
    int booted = sysctlbyname("kern.boottime", &boot, &size, NULL, 0) == 0 &&
                 size == sizeof(boot) && boot.tv_sec > 0;
    if (booted && point && (down || active)) {
        printf("{\"carrier\":\"PPPoE\",\"boot\":\"%jd.%06jd\",",
               (intmax_t)boot.tv_sec, (intmax_t)boot.tv_usec);
        if (down) {
            printf("\"instance\":\"down\",");
        } else {
            /* ng_iface may report LINK_STATE_UNKNOWN even when IPCP is up. */
            state = "Up";
            printf("\"instance\":\"%u.%u.%u.%u.%u\",\"pppIPv6\":%s,",
                   last.iface, last.ppp, last.tee, last.pppoe, last.mss,
                   first.ipv6 == last.ipv6 && last.ipv6 >= 0 ? boolean(last.ipv6) : "null");
        }
    } else if (booted && data->ifi_type == IFT_ETHER && data->ifi_lastchange.tv_sec > 0) {
        printf("{\"carrier\":\"Ethernet\",\"boot\":\"%jd.%06jd\","
               "\"instance\":\"%jd.%06jd\",",
               (intmax_t)boot.tv_sec, (intmax_t)boot.tv_usec,
               (intmax_t)data->ifi_lastchange.tv_sec, (intmax_t)data->ifi_lastchange.tv_usec);
    } else {
        printf("{");
    }
    int fd = socket(AF_INET6, SOCK_DGRAM, 0);
    struct in6_ndireq nd = {0};
    strlcpy(nd.ifname, dev, sizeof(nd.ifname));
    const char *enabled = "null";
    if (fd >= 0 && ioctl(fd, SIOCGIFINFO_IN6, &nd) == 0)
        enabled = boolean(!(nd.ndi.flags & ND6_IFF_IFDISABLED));
    printf("\"index\":%u,\"link\":\"%s\",\"ipv6Enabled\":%s", index, state, enabled);
    const int families[] = {AF_INET, AF_INET6};
    for (int k = 0; k < 2; k++) {
        printf(",\"IPv%d\":[", k == 0 ? 4 : 6);
        int comma = 0;
        for (const struct ifaddrs *i = head; i; i = i->ifa_next) {
            if (strcmp(i->ifa_name, dev) || !i->ifa_addr || i->ifa_addr->sa_family != families[k])
                continue;
            if (comma)
                putchar(',');
            address(fd, i, families[k]);
            comma = 1;
        }
        putchar(']');
    }
    freeifaddrs(head);
    if (fd >= 0)
        close(fd);
    struct timespec ts;
    if (index != if_nametoindex(dev) || clock_gettime(CLOCK_MONOTONIC, &ts) != 0)
        return 1;
    time_t observed = time(NULL);
    if (observed <= 0)
        return 1;
    printf(",\"now\":%jd,\"monotonic\":%jd,\"observed\":%jd}\n",
           (intmax_t)ts.tv_sec, (intmax_t)ts.tv_sec * 1000 + ts.tv_nsec / 1000000,
           (intmax_t)observed);
    return fflush(stdout) || ferror(stdout);
}

int
main(int argc, char **argv)
{
    int pair = argc == 3 && !strcmp(argv[1], "--pair");
    if (argc != 2 && !pair)
        return 2;
    const char *dev = argv[pair ? 2 : 1];
    if (!dev[0] || strlen(dev) >= IFNAMSIZ || !strcmp(dev, "--pair") || (pair && !strcmp(dev, "--local")))
        return 2;
    /* Reopen sockets and reacquire index, session and addresses for each line. */
    return observe(dev) || (pair && observe(dev));
}
