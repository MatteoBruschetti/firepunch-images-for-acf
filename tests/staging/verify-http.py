"""Check the public staging page and its images from the GitHub runner."""

import hashlib
import json
import subprocess
import sys
from html.parser import HTMLParser
from pathlib import Path
from tempfile import TemporaryDirectory
from urllib.parse import urljoin, urlsplit


def origin(url):
    parts = urlsplit(url)
    return parts.scheme, parts.hostname, parts.port or (443 if parts.scheme == 'https' else 80)


def require_staging(url, site):
    if origin(url) != origin(site) or urlsplit(url).username is not None:
        raise ValueError(f'URL is outside staging: {url}')


def get(site, url, mime, accept=None):
    # Use the same HTTP client as the staging deploy. Check each redirect before following it.
    with TemporaryDirectory() as work:
        body = Path(work) / 'response'
        for _ in range(6):
            require_staging(url, site)
            result = subprocess.run(
                ['curl', '--silent', '--show-error', '--max-time', '15', '--proto', '=http,https',
                 '--header', f'Accept: {accept or mime}', '--output', str(body),
                 '--write-out', '%{json}\n%{header_json}', '--', url],
                capture_output=True,
                text=True,
                check=False,
            )
            if result.returncode:
                raise ValueError(f'{url} failed with curl exit {result.returncode}: {result.stderr.strip()}')
            metadata_json, headers_json = result.stdout.split('\n', 1)
            metadata, headers = json.loads(metadata_json), json.loads(headers_json)
            status = metadata['response_code']
            if 300 <= status < 400 and metadata['redirect_url']:
                url = metadata['redirect_url']
                continue

            content_type = (metadata['content_type'] or '').partition(';')[0].strip().lower()
            if status != 200 or content_type != mime or not body.stat().st_size:
                server = ', '.join(headers.get('server', [])) or 'unknown'
                authentication = ', authentication requested' if 'www-authenticate' in headers else ''
                raise ValueError(
                    f'{url} returned HTTP {status} {content_type or "(no Content-Type)"} '
                    f'(server: {server}{authentication}); expected HTTP 200 {mime} with a body.'
                )
            return body.read_bytes()
        raise ValueError(f'Too many redirects while requesting {url}.')


class GutenbergImages(HTMLParser):
    def __init__(self):
        super().__init__()
        self.sources = None
        self.images = []

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'picture':
            self.sources = {}
        elif tag == 'source' and self.sources is not None and attrs.get('srcset'):
            self.sources[attrs.get('type')] = [part.split()[0] for part in attrs['srcset'].split(',') if part.strip()]
        elif tag == 'img':
            self.images.append((attrs, self.sources))

    def handle_endtag(self, tag):
        if tag == 'picture':
            self.sources = None


def verify(site, manifest):
    page = manifest['page']
    markup = GutenbergImages()
    markup.feed(get(site, page, 'text/html').decode('utf-8'))
    print(f'- Pagina Gutenberg <{page}> raggiungibile con HTTP 200.', flush=True)

    if sorted(image['mime'] for image in manifest['images']) != ['image/jpeg', 'image/png']:
        raise ValueError('The test attachments are not a JPEG and a PNG.')
    for image in manifest['images']:
        image_id = image['id']
        expected = image['url']
        matches = [(img, sources) for img, sources in markup.images if f'wp-image-{image_id}' in img.get('class', '').split()]
        if len(matches) != 1 or urljoin(page, matches[0][0].get('src', '')) != expected:
            raise ValueError(f'Gutenberg image {image_id} does not retain its original img src.')

        _, sources = matches[0]
        mode = 'markup'
        if sources is None and manifest['server']:
            mode = 'server'
            for mime in ('image/avif', 'image/webp'):
                get(site, expected, mime)
        else:
            for mime in ('image/avif', 'image/webp'):
                if not sources or not sources.get(mime):
                    raise ValueError(f'Gutenberg image {image_id} has no {mime} source.')
                for url in sources[mime]:
                    get(site, urljoin(page, url), mime)

        original = get(site, expected, image['mime'], accept=image['mime'] + ',image/avif;q=0,image/webp;q=0')
        if hashlib.sha256(original).hexdigest() != image['sha256']:
            raise ValueError(f'Fallback for attachment {image_id} does not match the stored original.')
        print(f'- Allegato `{image_id}` ({image["mime"]}, modalità {mode}). HTTP 200 con AVIF e WebP corretti, fallback identico all’originale.', flush=True)


if __name__ == '__main__':
    try:
        verify(sys.argv[1], json.loads(Path(sys.argv[2]).read_text()))
    except (OSError, ValueError, KeyError) as error:
        sys.exit(f'Staging HTTP check failed: {error}')
