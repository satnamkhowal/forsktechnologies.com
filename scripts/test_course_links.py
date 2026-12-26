"""Run offline with python scripts/test_course_links.py."""
from html.parser import HTMLParser
from pathlib import Path
import unittest
from urllib.parse import urlsplit


class Links(HTMLParser):
    def __init__(self):
        super().__init__()
        self.urls = []

    def handle_starttag(self, tag, attrs):
        if tag == "a":
            self.urls.append(dict(attrs).get("href", ""))


class CourseLinksTest(unittest.TestCase):
    def test_guide_destinations(self):
        root = Path(__file__).resolve().parents[1]
        pages = sorted(root.glob("blog/*-course-jaipur/index.html"))
        self.assertTrue(pages)
        for page in pages:
            with self.subTest(guide=page.parent.name):
                links = Links()
                links.feed(page.read_text(encoding="utf-8"))
                school = []
                for href in links.urls:
                    url = urlsplit(href)
                    self.assertNotEqual(url.path.rstrip("/"), "/software-company-in-jaipur")
                    if url.hostname == "forskcodingschool.com":
                        self.assertEqual(url.scheme, "https")
                        self.assertFalse(url.query)
                        school.append(url.path)
                    elif url.path.startswith("/"):
                        local = root / url.path.lstrip("/")
                        if local.is_dir():
                            local = local / "index.html"
                        self.assertTrue(local.is_file(), href)
                self.assertEqual(len(school), 1)
                self.assertRegex(school[0], r"^/(courses|[a-z0-9-]+-course-jaipur)$")


if __name__ == "__main__":
    unittest.main()
