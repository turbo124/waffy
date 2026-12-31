"""Check the APT candidate before allowing its installation scripts to run."""
import sys

import apt

version, sha256 = sys.argv[1:]
candidate = apt.Cache()["nginx"].candidate
if candidate is None or candidate.version != version:
    sys.exit(f"APT must select nginx={version}")
# An installed package also has a synthetic 'now' entry for the dpkg status database.
sources = [origin for origin in candidate.origins if origin.archive != "now"]
if len(sources) != 1 or not sources[0].trusted or sources[0].site != "nginx.org" or sources[0].archive != "stable":
    sys.exit("Expected a single trusted nginx.org stable source")
if candidate.record.get("SHA256") != sha256:
    sys.exit("APT package does not match the reviewed nginx.org checksum")
