/* OPNsense 26.7 isolated lab only. Read-only, no plugin integration. */
#include <sys/types.h>
#include <sys/socket.h>
#include <sys/ioctl.h>
#include <net/if.h>
#include <netinet/in.h>
#include <netinet6/in6_var.h>
#include <netinet6/nd6.h>
#include <arpa/inet.h>
#include <err.h>
#include <errno.h>
#include <ifaddrs.h>
#include <inttypes.h>
#include <stdio.h>
#include <string.h>
#include <time.h>
#include <unistd.h>

static void
lifetime(const char *key, uint32_t interval, time_t end, time_t now)
{
    printf(" %s=%" PRIu32 "@%jd/", key, interval, (intmax_t)end);
    if (interval == ND6_INFINITE_LIFETIME)
        printf("inf");
    else
        printf("%jd", end > now ? (intmax_t)(end - now) : (intmax_t)0);
}

static int
read_one(int fd, const char *dev, const struct sockaddr_in6 *addr)
{
    struct in6_ifreq flags = {0}, life = {0};
    struct timespec ts;
    char ip[INET6_ADDRSTRLEN];

    if (!inet_ntop(AF_INET6, &addr->sin6_addr, ip, sizeof(ip)))
        err(1, "inet_ntop");
    strlcpy(flags.ifr_name, dev, sizeof(flags.ifr_name));
    flags.ifr_addr = *addr;
    life = flags; /* Both ioctls overwrite the same union. */
    int fe = ioctl(fd, SIOCGIFAFLAG_IN6, &flags) < 0 ? errno : 0;
    int le = ioctl(fd, SIOCGIFALIFETIME_IN6, &life) < 0 ? errno : 0;
    if (clock_gettime(CLOCK_MONOTONIC_FAST, &ts))
        err(1, "clock");
    if (fe || le) {
        printf("%s %s incomplete flags_errno=%d life_errno=%d\n", dev, ip, fe, le);
        return 1;
    }
    unsigned f = flags.ifr_ifru.ifru_flags6;
    const struct in6_addrlifetime *lt = &life.ifr_ifru.ifru_lifetime;
    printf("%s %s t=%jd flags=%#x", dev, ip, (intmax_t)ts.tv_sec, f);
    if (f & IN6_IFF_AUTOCONF) printf(" autoconf");
    if (f & IN6_IFF_TEMPORARY) printf(" temporary");
    if (f & IN6_IFF_DEPRECATED) printf(" deprecated");
    if (f & IN6_IFF_TENTATIVE) printf(" tentative");
    if (f & IN6_IFF_DUPLICATED) printf(" duplicated");
    if (f & IN6_IFF_DETACHED) printf(" detached");
    if (f & IN6_IFF_ANYCAST) printf(" anycast");
    lifetime("p", lt->ia6t_pltime, lt->ia6t_preferred, ts.tv_sec);
    lifetime("v", lt->ia6t_vltime, lt->ia6t_expire, ts.tv_sec);
    putchar('\n');
    return 0;
}

int
main(int argc, char **argv)
{
    if (argc < 2 || argc > 3 || strlen(argv[1]) >= IFNAMSIZ)
        errx(2, "usage: probe interface [global-ipv6]");
    const char *dev = argv[1];
    if (!if_nametoindex(dev))
        errx(1, "unknown interface");
    int fd = socket(AF_INET6, SOCK_DGRAM, 0);
    if (fd < 0)
        err(1, "socket");
    if (argc == 3) {
        /* Re-query a known address after deletion to test stale observations. */
        struct sockaddr_in6 addr = {.sin6_len = sizeof(addr), .sin6_family = AF_INET6};
        if (inet_pton(AF_INET6, argv[2], &addr.sin6_addr) != 1 || IN6_IS_ADDR_LINKLOCAL(&addr.sin6_addr))
            errx(2, "expected non-link-local IPv6");
        return read_one(fd, dev, &addr);
    }
    struct ifaddrs *head;
    if (getifaddrs(&head))
        err(1, "getifaddrs");
    int count = 0, bad = 0;
    for (struct ifaddrs *i = head; i; i = i->ifa_next) {
        if (i->ifa_addr && i->ifa_addr->sa_family == AF_INET6 && !strcmp(dev, i->ifa_name)) {
            count++;
            bad |= read_one(fd, dev, (const struct sockaddr_in6 *)i->ifa_addr);
        }
    }
    freeifaddrs(head);
    close(fd);
    if (!count)
        errx(1, "no IPv6 samples");
    return bad;
}
