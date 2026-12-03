import http.server
import socketserver
import webbrowser
import os

PORT = 8080
DIRECTORY = os.path.dirname(os.path.abspath(__file__))

class PreviewHandler(http.server.SimpleHTTPRequestHandler):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, directory=DIRECTORY, **kwargs)

    def do_GET(self):
        if self.path == '/' or self.path == '/index.php':
            self.path = '/preview.html'
        return super().do_GET()

if __name__ == "__main__":
    url = f"http://localhost:{PORT}/preview.html"
    print(f"স্মার্ট ক্লিনিক ও ফার্মেসি সার্ভার চালু হয়েছে: {url}")
    webbrowser.open(url)
    with socketserver.TCPServer(("", PORT), PreviewHandler) as httpd:
        httpd.serve_forever()
