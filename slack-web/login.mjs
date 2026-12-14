// Only localhost or an SSH local forward may load the temporary sign-in viewer.
import http from 'node:http';
import net from 'node:net';
const host = '127.0.0.1:6091';
const server = http.createServer((req, res) => {
  if (req.headers.host !== host || !req.url.startsWith('/')) return res.writeHead(403).end();
  const upstream = http.get({ host: '127.0.0.1', port: 6081, path: req.url }, (r) => {
    res.writeHead(r.statusCode, { ...r.headers, 'X-Frame-Options': 'DENY', 'Cache-Control': 'no-store' });
    r.pipe(res);
  });
  upstream.on('error', () => res.writeHead(503).end());
});
server.on('upgrade', (req, socket, head) => {
  if (req.headers.host !== host || req.headers.origin !== 'http://' + host || req.url !== '/websockify')
    return socket.destroy();
  const remote = net.connect(6081, '127.0.0.1', () => {
    remote.write(
      'GET /websockify HTTP/1.1\r\n' +
        Object.entries(req.headers)
          .map(([k, v]) => k + ': ' + v)
          .join('\r\n') +
        '\r\n\r\n',
    );
    remote.write(head);
    remote.pipe(socket).pipe(remote);
  });
  remote.on('error', () => socket.destroy());
  socket.on('error', () => remote.destroy());
});
if (process.env.LOGIN_SOCKET) server.listen(process.env.LOGIN_SOCKET);
else server.listen(6091, '0.0.0.0');
