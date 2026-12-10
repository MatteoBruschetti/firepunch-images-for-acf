"""Check the public staging page and its images from the GitHub runner."""

import hashlib
import json
import sys
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import urljoin, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener


def origin(url):
    parts = urlsplit(url)
    return parts.scheme, parts.hostname, parts.port or (443 if parts.scheme == 'https' else 80)


def require_staging(url, site):
    if origin(url) != origin(site) or urlsplit(url).username is not None:
        raise ValueError(f'URL is outside staging: {url}')


class StagingRedirect(HTTPRedirectHandler):
    def __init__(self, site):
        self.site = site

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        require_staging(newurl, self.site)
        return super().redirect_request(req, fp, code, msg, headers, newurl)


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
    client = build_opener(StagingRedirect(site))

    def get(url, mime, accept=None):
        require_staging(url, site)
        request = Request(url, headers={'Accept': accept or mime})
        with client.open(request, timeout=15) as response:
            actual_type = response.headers.get_content_type()
            body = response.read()
            if response.status != 200 or actual_type != mime or not body:
                raise ValueError(f'{url} returned HTTP {response.status} {actual_type}; expected 200 {mime}.')
            return body

    page = manifest['page']
    markup = GutenbergImages()
    markup.feed(get(page, 'text/html').decode('utf-8'))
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
                get(expected, mime)
        else:
            for mime in ('image/avif', 'image/webp'):
                if not sources or not sources.get(mime):
                    raise ValueError(f'Gutenberg image {image_id} has no {mime} source.')
                for url in sources[mime]:
                    get(urljoin(page, url), mime)

        original = get(expected, image['mime'], accept=image['mime'] + ',image/avif;q=0,image/webp;q=0')
        if hashlib.sha256(original).hexdigest() != image['sha256']:
            raise ValueError(f'Fallback for attachment {image_id} does not match the stored original.')
        print(f'- Allegato `{image_id}` ({image["mime"]}, modalità {mode}). HTTP 200 con AVIF e WebP corretti, fallback identico all’originale.', flush=True)


if __name__ == '__main__':
    try:
        verify(sys.argv[1], json.loads(Path(sys.argv[2]).read_text()))
    except (OSError, ValueError, KeyError) as error:
        sys.exit(f'Staging HTTP check failed: {error}')
