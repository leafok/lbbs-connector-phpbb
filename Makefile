PREFIX ?= /usr/local
CONNECTOR_DIR ?= $(PREFIX)/lbbs-connector-phpbb
DESTDIR ?=
PHPBB_ROOT ?=

.DEFAULT_GOAL := help

.PHONY: help install install-phpbb

help:
	@echo "Usage:"
	@echo "  make install [PREFIX=/usr/local] [DESTDIR=...]"
	@echo "      Install the worker and extension to $(DESTDIR)$(CONNECTOR_DIR)"
	@echo "  make install-phpbb PHPBB_ROOT=/path/to/phpBB3 [PREFIX=/usr/local]"
	@echo "      Install and link the extension into phpBB"

install:
	install -d -m 755 $(DESTDIR)$(CONNECTOR_DIR)/bin \
		$(DESTDIR)$(CONNECTOR_DIR)/ext/lbbs/connector
	install -m 755 bin/lbbs-worker.php $(DESTDIR)$(CONNECTOR_DIR)/bin/lbbs-worker.php
	cp -R ext/lbbs/connector/. $(DESTDIR)$(CONNECTOR_DIR)/ext/lbbs/connector/
	find $(DESTDIR)$(CONNECTOR_DIR)/ext/lbbs/connector -type d -exec chmod 755 {} +
	find $(DESTDIR)$(CONNECTOR_DIR)/ext/lbbs/connector -type f -exec chmod 644 {} +
	install -m 644 LICENSE README.md README.zh_CN.md $(DESTDIR)$(CONNECTOR_DIR)/

install-phpbb:
	@test -n "$(PHPBB_ROOT)" || { echo "PHPBB_ROOT is required" >&2; exit 1; }
	@if [ -e "$(PHPBB_ROOT)/ext/lbbs/connector" ] && [ ! -L "$(PHPBB_ROOT)/ext/lbbs/connector" ]; then \
		echo "Existing $(PHPBB_ROOT)/ext/lbbs/connector is not a symlink; remove it or create the link manually" >&2; \
		exit 1; \
	fi
	@$(MAKE) --no-print-directory install
	install -d -m 755 "$(PHPBB_ROOT)/ext/lbbs"
	ln -sfn "$(CONNECTOR_DIR)/ext/lbbs/connector" "$(PHPBB_ROOT)/ext/lbbs/connector"
	@echo "Enable the extension in phpBB and purge the cache with:"
	@echo "  sudo sh -c 'php \"$(PHPBB_ROOT)/bin/phpbbcli.php\" extension:enable lbbs/connector || true; php \"$(PHPBB_ROOT)/bin/phpbbcli.php\" cache:purge'"
