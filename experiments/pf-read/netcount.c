/* FreeBSD 15.1 lab only. Use via count.php, never during timing runs. */
#include <sys/types.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <netlink/netlink_generic.h>
#include <dlfcn.h>
#include <errno.h>
#include <stdatomic.h>
#include <stdint.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

static int (*real_socket)(int, int, int);
static ssize_t (*real_send)(int, const void *, size_t, int);
/* snl_init opens a fresh socket, never dup()s it. FreeBSD's shared netlink
 * protosw does not expose the per-PCB protocol through SO_PROTOCOL. */
static _Atomic unsigned char generic[4096];

/* One private inherited file per target. Only record type, command and
 * family ID. A single write shares the file offset across worker threads. */
static void
record(unsigned char type, unsigned char cmd, uint16_t family)
{
    unsigned char row[] = {type, cmd, family & 255, family >> 8};
    if (write(3, row, sizeof(row)) != (ssize_t)sizeof(row))
        _exit(125);
}

__attribute__((constructor)) static void
start(void)
{
    struct stat st;
    const char *lab = getenv("ENAT_DISPOSABLE_LAB");
    if (!lab || strcmp(lab, "1") || fstat(3, &st) || !S_ISREG(st.st_mode) ||
        st.st_uid != geteuid() || (st.st_mode & 077) || st.st_size)
        _exit(125);
    real_socket = dlsym(RTLD_NEXT, "socket");
    real_send = dlsym(RTLD_NEXT, "send");
    if (!real_socket || !real_send)
        _exit(125);
    record('B', 0, 0);
}

__attribute__((destructor)) static void
finish(void)
{
    record('E', 0, 0);
}

int
socket(int domain, int type, int protocol)
{
    int fd = real_socket(domain, type, protocol);
    if (fd >= 0) {
        if ((size_t)fd >= sizeof(generic) / sizeof(generic[0]))
            _exit(125);
        generic[fd] = domain == AF_NETLINK && protocol == NETLINK_GENERIC;
    }
    return fd;
}

ssize_t
send(int fd, const void *data, size_t len, int flags)
{
    ssize_t n = real_send(fd, data, len, flags);
    int saved = errno;
    if (n <= 0 || (size_t)fd >= sizeof(generic) / sizeof(generic[0]) || !generic[fd])
        return n;
    if ((size_t)n != len)
        _exit(125);
    const unsigned char *p = data;
    record('S', 0, 0);
    while (len) {
        struct nlmsghdr h;
        struct genlmsghdr g;
        if (len < sizeof(h) + sizeof(g))
            _exit(125);
        memcpy(&h, p, sizeof(h));
        size_t step = NLMSG_ALIGN((size_t)h.nlmsg_len);
        if (h.nlmsg_len < sizeof(h) + sizeof(g) || step > len ||
            h.nlmsg_type < GENL_MIN_ID || !(h.nlmsg_flags & NLM_F_REQUEST))
            _exit(125);
        memcpy(&g, p + sizeof(h), sizeof(g));
        record('M', g.cmd, h.nlmsg_type);
        len -= step;
        p += step;
    }
    errno = saved;
    return n;
}
