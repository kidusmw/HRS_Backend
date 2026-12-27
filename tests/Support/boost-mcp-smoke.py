"""Exercise Boost's local stdio MCP discovery without invoking mutation tools."""
import json
import selectors
import subprocess
import time

process = subprocess.Popen(
    ["php", "artisan", "boost:mcp"], stdin=subprocess.PIPE,
    stdout=subprocess.PIPE, stderr=None, text=False,
)
selector = selectors.DefaultSelector()
selector.register(process.stdout, selectors.EVENT_READ)
buffer = bytearray()

def send(message):
    process.stdin.write((json.dumps(message) + "\n").encode())
    process.stdin.flush()

def response(request_id):
    deadline = time.monotonic() + 20
    while time.monotonic() < deadline:
        if b"\n" in buffer:
            line, _, rest = buffer.partition(b"\n")
            buffer[:] = rest
            if not line.strip():
                continue
            message = json.loads(line)
            if message.get("id") == request_id:
                assert "error" not in message, message
                return message["result"]
            continue
        if not selector.select(max(0, deadline-time.monotonic())):
            break
        import os
        chunk = os.read(process.stdout.fileno(), 65536)
        if not chunk:
            break
        buffer.extend(chunk)
    raise RuntimeError(f"No MCP response for request {request_id}")

try:
    send({"jsonrpc":"2.0","id":1,"method":"initialize","params":{
        "protocolVersion":"2024-11-05","capabilities":{},
        "clientInfo":{"name":"hrs-ci-smoke","version":"1.0"}
    }})
    info = response(1)
    print("BOOST MCP SERVER:", info.get("serverInfo"))
    send({"jsonrpc":"2.0","method":"notifications/initialized"})
    send({"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}})
    tools = response(2)["tools"]
    names = sorted(tool["name"] for tool in tools)
    print("BOOST MCP TOOLS:", names)
    assert names, "No MCP tools advertised"
finally:
    process.terminate()
    try:
        process.wait(timeout=5)
    except subprocess.TimeoutExpired:
        process.kill()
        process.wait()
