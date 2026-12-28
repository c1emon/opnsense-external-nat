# Invoked by Mk/plugins.mk at staging time. Only the executable goes into the package.
LOCALBASE?=	/usr/local
HELPER=		${LOCALBASE}/libexec/external-nat-ifprobe

install:
	@set -e; bin=$$(mktemp); trap 'test ! -e "$$bin" || unlink "$$bin"' EXIT; \
	    ${CC} ${CFLAGS} -Wall -Wextra -o "$$bin" ifprobe.c pppoe.c -lnetgraph; \
	    install -d ${DESTDIR}${LOCALBASE}/libexec; \
	    install -s -m 0550 "$$bin" ${DESTDIR}${HELPER}

plist:
	@echo ${HELPER}
