# A fake router for tests/container/run.sh: an SSH server with the user "lg" that answers two commands with
# the captured answers of fixtures/. Built with the repository as context:
#   docker build -f tests/container/router/Dockerfile .
FROM alpine:3.22
RUN set -eux; \
    apk add --no-cache openssh-server; \
    adduser -D -s /bin/sh lg; \
    sed -i 's/^lg:!/lg:*/' /etc/shadow; \
    install -d -o lg -g lg -m 700 /home/lg/.ssh; \
    ssh-keygen -A; \
    printf 'PasswordAuthentication no\nAllowUsers lg\nForceCommand /usr/local/bin/answer\n' >> /etc/ssh/sshd_config
COPY tests/container/router/answer.sh /usr/local/bin/answer
COPY fixtures/bgp-summary.json fixtures/r4-google.json /fixtures/
RUN chmod 755 /usr/local/bin/answer
EXPOSE 22
CMD ["/usr/sbin/sshd", "-D", "-e"]
