.PHONY: help secrets smoke
help:
	@echo "Available targets:"
	@echo "  make secrets  - Print and compare shared secrets across containers"
	@echo "  make smoke    - Run MCP read smoke (health, objects, fields, query)"

secrets:
	./scripts/print-secrets.sh

smoke:
	./scripts/mcp_smoke_read.sh
