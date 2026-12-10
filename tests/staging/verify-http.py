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
        self.noscript = False
        self.in_title = False
        self.title = ''
        self.post_content_theme = ''

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'picture':
            self.sources = {}
        elif tag == 'source' and self.sources is not None:
            srcset = attrs.get('data-srcset') or attrs.get('srcset') or ''
            self.sources[attrs.get('type')] = [part.split()[0] for part in srcset.split(',') if part.strip()]
        elif tag == 'img':
            sources = None if self.sources is None else self.sources.copy()
            self.images.append((attrs, sources, self.noscript))
        elif tag == 'noscript':
            self.noscript = True
        elif tag == 'title':
            self.in_title = True
        elif tag == 'span' and attrs.get('data-firepunch-post-content'):
            self.post_content_theme = attrs['data-firepunch-post-content']

    def handle_endtag(self, tag):
        if tag == 'picture':
            self.sources = None
        elif tag == 'noscript':
            self.noscript = False
        elif tag == 'title':
            self.in_title = False

    def handle_data(self, data):
        if self.in_title:
            self.title = (self.title + data)[:120]


def verify_original(site, url, image):
    mime = image['mime']
    original = get(site, url, mime, accept=f'{mime},image/avif;q=0,image/webp;q=0')
    if hashlib.sha256(original).hexdigest() != image['sha256']:
        raise ValueError(f'{url} serves {mime} but its bytes differ from the stored original.')


def verify_uploaded_files(site, image):
    for mime, variant in image['variants'].items():
        body = get(site, variant['url'], mime)
        if hashlib.sha256(body).hexdigest() != variant['sha256']:
            raise ValueError(f'{variant["url"]} serves {mime} but its bytes differ from the FirePunch variant.')
    verify_original(site, image['url'], image)


def verify_gutenberg_image(site, page, markup, image, server):
    image_id = image['id']
    matches = [(img, sources, noscript) for img, sources, noscript in markup.images
               if f'wp-image-{image_id}' in (img.get('class') or '').split() or img.get('alt') == image['alt']]
    rendered = [(img, sources) for img, sources, noscript in matches if not noscript]
    if len(rendered) != 1:
        raise ValueError(f'Gutenberg image {image_id}: expected one rendered img, found {len(rendered)} '
                         f'out of {len(markup.images)} images, page title {markup.title.strip()!r}.')

    img, sources = rendered[0]
    lazy_url = img.get('data-src') or img.get('data-lazy-src')
    src = lazy_url or img.get('src')
    if not src or src.startswith('data:'):
        raise ValueError(f'Gutenberg image {image_id} has no HTTP candidate for the original fallback.')
    fallback = urljoin(page, src)
    print(f'Gutenberg image {image_id}: attachment {image["url"]}, HTML candidate {fallback}.', flush=True)
    verify_original(site, fallback, image)

    for noscript_img, _, noscript in matches:
        if noscript and noscript_img.get('src'):
            verify_original(site, urljoin(page, noscript_img['src']), image)

    if sources is None and server:
        for mime in image['variants']:
            get(site, fallback, mime)
    else:
        for mime in image['variants']:
            if not sources or not sources.get(mime):
                raise ValueError(f'Gutenberg image {image_id} has no {mime} source; found {list(sources or {})}.')
            for url in sources[mime]:
                get(site, urljoin(page, url), mime)


def verify(site, manifest):
    images = manifest['images']
    if sorted(image['mime'] for image in images) != ['image/jpeg', 'image/png']:
        raise ValueError('The test attachments are not a JPEG and a PNG.')
    errors = []
    for image in images:
        try:
            verify_uploaded_files(site, image)
        except (OSError, ValueError) as error:
            errors.append(f'Upload HTTP {image["id"]}: {error}')
        else:
            print(f'- File pubblicati per `{image["id"]}`. HTTP 200, Content-Type e hash corretti per originale, AVIF e WebP.', flush=True)

    page = manifest['page']
    markup = GutenbergImages()
    try:
        markup.feed(get(site, page, 'text/html').decode('utf-8'))
    except (OSError, ValueError) as error:
        errors.append(f'Gutenberg page: {error}')
    else:
        print(f'- Pagina Gutenberg <{page}> raggiungibile con HTTP 200.', flush=True)
        preview_theme = manifest.get('preview_theme')
        if preview_theme:
            if markup.post_content_theme == preview_theme:
                print(f'- Il tema `{preview_theme}` ha eseguito il blocco Post Content nel frontend.', flush=True)
            else:
                errors.append(f'The Post Content block did not render with {preview_theme}. '
                              f'Page title: {markup.title.strip()!r}.')
        for image in images:
            try:
                verify_gutenberg_image(site, page, markup, image, manifest['server'])
            except (OSError, ValueError) as error:
                errors.append(f'Gutenberg {image["id"]}: {error}')
            else:
                print(f'- Gutenberg `{image["id"]}`. AVIF e WebP serviti correttamente e fallback identico all’originale.', flush=True)
    if errors:
        raise ValueError('\n'.join(errors))


if __name__ == '__main__':
    try:
        verify(sys.argv[1], json.loads(Path(sys.argv[2]).read_text()))
    except (OSError, ValueError, KeyError) as error:
        sys.exit(f'Staging HTTP check failed: {error}')
