import json, urllib.request, urllib.parse, http.cookiejar, subprocess, uuid, io
B = 'http://127.0.0.1/hospital-management-system/'
def sql(q):
    return subprocess.run(['mysql','-uroot','hospital_db','-N','-e',q],capture_output=True,text=True).stdout.strip()
def multipart(fields, files):
    bd = uuid.uuid4().hex; out = io.BytesIO()
    for k, v in fields.items():
        vals = v if isinstance(v, list) else [v]
        for x in vals:
            kk = k + '[]' if isinstance(v, list) else k
            out.write(('--%s\r\nContent-Disposition: form-data; name="%s"\r\n\r\n%s\r\n' % (bd, kk, x)).encode())
    for k, (fn, content, ctype) in files.items():
        out.write(('--%s\r\nContent-Disposition: form-data; name="%s"; filename="%s"\r\nContent-Type: %s\r\n\r\n' % (bd, k, fn, ctype)).encode()); out.write(content); out.write(b'\r\n')
    out.write(('--%s--\r\n' % bd).encode())
    return out.getvalue(), 'multipart/form-data; boundary=' + bd
class Client:
    def __init__(self):
        self.cj = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.cj))
        self.csrf = None
    def raw(self, path, data=None, files=None, headers=None, method=None, token=True):
        url = B + path; body = None; h = dict(headers or {})
        if data is not None or files:
            if token and self.csrf and 'X-CSRF-Token' not in h: h['X-CSRF-Token'] = self.csrf
            if files:
                body, ct = multipart(data or {}, files); h['Content-Type'] = ct
            else:
                body = urllib.parse.urlencode({(k + '[]' if isinstance(v, list) else k): v for k, v in data.items()}, doseq=True).encode()
        req = urllib.request.Request(url, data=body, headers=h, method=method)
        try:
            r = self.op.open(req); return r.status, r.read(), r.headers
        except urllib.error.HTTPError as e:
            return e.code, e.read(), e.headers
    def call(self, path, data=None, files=None, **kw):
        c, b, h = self.raw(path, data, files, **kw)
        try: j = json.loads(b.decode())
        except Exception: j = None
        return c, j
    def get_csrf(self):
        c, j = self.call('api/me.php'); self.csrf = j['csrf']; return j
    def login(self, login, pw):
        self.get_csrf()
        c, j = self.call('api/login.php', {'login': login, 'password': pw})
        if c == 200 and j.get('csrf'): self.csrf = j['csrf']
        return c, j
    def me(self): return self.call('api/me.php')[1]
    def perms(self): return set(self.me().get('permissions', []))
def mk(login=None, pw='Test@1234'):
    c = Client(); c.get_csrf()
    if login: 
        code, j = c.login(login, pw); assert code == 200, (login, code, j)
    return c
PNG = bytes.fromhex('89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d49444154789c6360000002000001e221bc330000000049454e44ae426082')
PDF = b'%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n'
