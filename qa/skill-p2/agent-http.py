"""Run from the repository root. Temporary local server, test-only transaction per request."""
import os, secrets, socket, subprocess, sys, tempfile, time
from pathlib import Path
root = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(root / "agent"))
from zhjj_agent.client import AgentClient
from zhjj_agent.entitlement import EntitlementGuard
from zhjj_agent.storage import Storage

with socket.socket() as sock:
    sock.bind(("127.0.0.1", 0))
    port = sock.getsockname()[1]
token = secrets.token_hex(24)
env = dict(os.environ, DB_HOST="127.0.0.1", DB_PORT="33427", APP_ENV="testing",
           DB_DATABASE="summon_mecha_step10_test", P2_TEST_TOKEN=token, NO_PROXY="127.0.0.1")
os.environ["NO_PROXY"] = "127.0.0.1"
server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", str(Path(__file__).with_suffix(".php").resolve())],
                          cwd=root / "my-bagisto-store", env=env)
try:
    for _ in range(100):
        try:
            socket.create_connection(("127.0.0.1", port), timeout=.1).close()
            break
        except OSError:
            time.sleep(.05)
    with tempfile.TemporaryDirectory() as temp:
        client = AgentClient(f"http://127.0.0.1:{port}", "QA-local-P2", agent_key=token)
        guard = EntitlementGuard(client, Storage(temp))
        for version, grant, expected in [(19, 101, "OK"), (20, 101, "VERSION_MISMATCH"),
                                          (19, 102, "EXPIRED"), (19, 103, "REVOKED")]:
            result = guard.authorize_execution("901", version, grant)
            print(version, grant, result)
            assert result == (expected == "OK", expected, "platform")
finally:
    server.terminate()
    server.wait(timeout=10)
