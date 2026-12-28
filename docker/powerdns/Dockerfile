# Pinned to the patch release, like the other images. 4.9 receives critical fixes only.
FROM powerdns/pdns-auth-49:4.9.21

# The image runs as the unprivileged user pdns, which has to write its configuration at start.
USER root
COPY --chmod=0644 pdns.conf /etc/powerdns/pdns.conf.tpl
COPY --chmod=0755 entrypoint.sh /entrypoint.sh
RUN chown -R pdns:pdns /etc/powerdns
USER pdns

ENTRYPOINT ["/entrypoint.sh"]
