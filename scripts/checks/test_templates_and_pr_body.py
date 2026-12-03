"""Guard GitHub Issue/PR templates, PR body validator boundaries, and workflow safety."""
import contextlib
import importlib.util
import io
import json
from pathlib import Path
import re
import tempfile
import unittest

import pr_body


ROOT = Path(__file__).resolve().parents[2]
ISSUE_DIR = ROOT / '.github/ISSUE_TEMPLATE'
PR_TEMPLATE = ROOT / '.github/PULL_REQUEST_TEMPLATE.md'
WORKFLOW_PATH = ROOT / '.github/workflows/pr-body-check.yml'
REPOSITORY = 'Mellowing-Potato/yanji-geo-saas'
VALID_FORM_TYPES = {'markdown', 'input', 'textarea', 'dropdown', 'checkboxes'}


def split_body_items(yaml_text):
    """Split top-level `- type:` blocks from a GitHub Issue Form YAML file."""
    body_section = yaml_text.split('\nbody:\n', 1)[1]
    parts = re.split(r'(?m)^  - type:\s*', body_section)
    items = []
    for part in parts[1:]:
        lines = part.splitlines()
        item_type = lines[0].strip()
        items.append((item_type, '\n'.join(lines)))
    return items


class IssueTemplateContractTest(unittest.TestCase):
    def assert_clean_text_file(self, path):
        raw = path.read_bytes()
        self.assertNotIn(b'\r', raw, f'{path.name} must use LF line endings')
        text = raw.decode('utf-8')
        for lineno, line in enumerate(text.splitlines(), 1):
            self.assertFalse(line.endswith((' ', '\t')), f'{path.name}:{lineno} has trailing whitespace')
            self.assertFalse(line.startswith('\t'), f'{path.name}:{lineno} uses tab indentation')
        return text

    def assert_valid_issue_form(self, path, expected_required_ids, expected_optional_ids):
        text = self.assert_clean_text_file(path)
        for key in ('name:', 'description:', 'title:', 'labels:', 'body:'):
            self.assertRegex(text, rf'(?m)^{re.escape(key)}', f'{path.name} missing top-level {key}')

        items = split_body_items(text)
        self.assertGreaterEqual(len(items), 3)
        found_required_ids = set()
        found_optional_ids = set()
        has_required_checkbox = False

        for item_type, block in items:
            self.assertIn(item_type, VALID_FORM_TYPES, f'{path.name} has invalid form type {item_type}')
            if item_type in ('markdown', 'checkboxes'):
                self.assertNotRegex(block, r'(?m)^\s+validations:',
                                    f'{path.name} {item_type} block must not declare validations:')
            if item_type == 'checkboxes' and re.search(r'(?m)^\s+required:\s*true$', block):
                has_required_checkbox = True
            id_match = re.search(r'(?m)^\s+id:\s*([A-Za-z0-9_-]+)$', block)
            if id_match and item_type in ('input', 'textarea', 'dropdown'):
                field_id = id_match.group(1)
                if re.search(r'(?m)^\s+validations:\n\s+required:\s*true$', block):
                    found_required_ids.add(field_id)
                else:
                    found_optional_ids.add(field_id)

        self.assertEqual(expected_required_ids, found_required_ids)
        self.assertEqual(expected_optional_ids, found_optional_ids)
        self.assertTrue(has_required_checkbox, f'{path.name} should include required confirmation checkbox')

        if importlib.util.find_spec('yaml') is not None:
            import yaml
            parsed = yaml.safe_load(text)
            self.assertIsInstance(parsed, dict)
            self.assertIsInstance(parsed.get('body'), list)

        return text

    def test_bug_report_template_enforces_diagnostics_and_redaction_boundaries(self):
        text = self.assert_valid_issue_form(
            ISSUE_DIR / 'bug_report.yml',
            expected_required_ids={'version', 'deployment', 'environment', 'steps', 'expected', 'actual'},
            expected_optional_ids={'logs'},
        )
        self.assertIn(f'https://github.com/{REPOSITORY}/security/advisories/new', text)
        self.assertIn('SECURITY.md', text)
        self.assertIn('example.com', text)
        self.assertIn('sk-test-', text)

    def test_feature_request_template_states_product_scope_and_required_fields(self):
        text = self.assert_valid_issue_form(
            ISSUE_DIR / 'feature_request.yml',
            expected_required_ids={'problem', 'proposal'},
            expected_optional_ids={'alternatives'},
        )
        self.assertIn(f'https://github.com/{REPOSITORY}/blob/main/README.md', text)
        self.assertIn(f'https://github.com/{REPOSITORY}/blob/main/docs/roadmap.md', text)
        self.assertIn('BYOK', text)

    def test_issue_chooser_config_keeps_security_and_doc_links(self):
        text = self.assert_clean_text_file(ISSUE_DIR / 'config.yml')
        self.assertIn('blank_issues_enabled: true', text)
        self.assertIn(f'url: https://github.com/{REPOSITORY}/security/advisories/new', text)
        self.assertIn(f'url: https://github.com/{REPOSITORY}#常见问题-faq', text)
        if importlib.util.find_spec('yaml') is not None:
            import yaml
            parsed = yaml.safe_load(text)
            self.assertIs(parsed['blank_issues_enabled'], True)
            self.assertEqual(len(parsed['contact_links']), 2)
            for link in parsed['contact_links']:
                for field in ('name', 'url', 'about'):
                    self.assertTrue(link.get(field))


class PullRequestTemplateAndValidatorTest(unittest.TestCase):
    def test_pr_template_contains_required_sections_and_safety_checklist(self):
        raw = PR_TEMPLATE.read_bytes()
        self.assertNotIn(b'\r', raw)
        text = raw.decode('utf-8')
        for lineno, line in enumerate(text.splitlines(), 1):
            self.assertFalse(line.endswith((' ', '\t')), f'PR template line {lineno} has trailing whitespace')
        self.assertIn('## 跑过的检查（必填）', text)
        self.assertIn('## 没跑的检查（必填）', text)
        self.assertIn('app/Services/Outbound/', text)
        self.assertIn('docs/roadmap.md', text)
        self.assertIn('example.com', text)
        self.assertIn('sk-test-', text)

    def test_unmodified_pr_template_is_rejected_until_both_check_sections_are_filled(self):
        template_text = PR_TEMPLATE.read_text(encoding='utf-8')
        findings = pr_body.validate_pr_body(template_text)
        self.assertEqual(
            [('checks_run', 'empty-section'), ('checks_not_run', 'empty-section')],
            [(item['section'], item['code']) for item in findings],
        )

    def test_filled_pr_body_passes_with_standard_and_variant_headings(self):
        standard = (
            '## 改动原因与范围（必填）\n\n新增 R3 模板。\n\n'
            '## 跑过的检查（必填）\n\n'
            '- `python3 scripts/checks/privacy.py`（退出码 0）\n\n'
            '## 没跑的检查（必填）\n\n'
            '- `scripts/test-linux.py`：未跑\n'
        )
        self.assertEqual([], pr_body.validate_pr_body(standard))

        variant = (
            '## 跑过的检查\n\n'
            '### 静态检查\n'
            '- `python3 scripts/checks/c1.py`：通过\n\n'
            '### 未跑的检查 (必填)\n'
            '- 真实桌面浏览器走查：未跑\n'
        )
        self.assertEqual([], pr_body.validate_pr_body(variant))

    def test_missing_empty_or_placeholder_sections_are_rejected(self):
        self.assertEqual(
            [('checks_run', 'missing-section'), ('checks_not_run', 'missing-section')],
            [(f['section'], f['code']) for f in pr_body.validate_pr_body(None)],
        )
        self.assertEqual(
            [('checks_run', 'missing-section'), ('checks_not_run', 'missing-section')],
            [(f['section'], f['code']) for f in pr_body.validate_pr_body('')],
        )

        only_run = '## 跑过的检查（必填）\n\n- `git diff --check`：通过\n'
        self.assertEqual(
            [('checks_not_run', 'missing-section')],
            [(f['section'], f['code']) for f in pr_body.validate_pr_body(only_run)],
        )

        only_not_run = '## 没跑的检查（必填）\n\n- Docker 构建：未跑\n'
        self.assertEqual(
            [('checks_run', 'missing-section')],
            [(f['section'], f['code']) for f in pr_body.validate_pr_body(only_not_run)],
        )

        placeholders = (
            '## 跑过的检查（必填）\n'
            '<!-- 注释不算内容 -->\n'
            '- \n'
            '* [ ] \n'
            '- TODO\n'
            '---\n\n'
            '## 没跑的检查（必填）\n'
            '- 待补\n'
            '- ...\n'
        )
        self.assertEqual(
            [('checks_run', 'empty-section'), ('checks_not_run', 'empty-section')],
            [(f['section'], f['code']) for f in pr_body.validate_pr_body(placeholders)],
        )

    def test_headings_inside_fenced_code_blocks_do_not_satisfy_required_sections(self):
        body = (
            '## 改动原因与范围（必填）\n\n'
            '```markdown\n'
            '## 跑过的检查（必填）\n'
            '- 示例命令\n\n'
            '## 没跑的检查（必填）\n'
            '- 示例未跑项\n'
            '```\n'
        )
        findings = pr_body.validate_pr_body(body)
        self.assertEqual(
            [('checks_run', 'missing-section'), ('checks_not_run', 'missing-section')],
            [(f['section'], f['code']) for f in findings],
        )

    def test_cli_github_event_and_file_modes_never_echo_pr_content(self):
        secret_fixture = 'sk-test-must-not-echo-in-ci-logs'
        with tempfile.TemporaryDirectory(prefix='pr-body-check-') as tmp:
            root = Path(tmp)

            valid_event = root / 'valid.json'
            valid_event.write_text(json.dumps({
                'pull_request': {
                    'body': (
                        '## 跑过的检查（必填）\n- privacy.py 通过\n\n'
                        '## 没跑的检查（必填）\n- 桌面手工走查：未跑\n'
                    ),
                },
            }), encoding='utf-8')
            buf = io.StringIO()
            with contextlib.redirect_stdout(buf):
                self.assertEqual(0, pr_body.main(['--github-event', str(valid_event)]))
            self.assertEqual([], json.loads(buf.getvalue()))

            invalid_event = root / 'invalid.json'
            invalid_event.write_text(json.dumps({
                'pull_request': {
                    'body': f'## 改动原因\n{secret_fixture}\n\n## 跑过的检查\n- privacy.py 通过\n',
                },
            }), encoding='utf-8')
            buf = io.StringIO()
            with contextlib.redirect_stdout(buf):
                self.assertEqual(1, pr_body.main(['--github-event', str(invalid_event)]))
            self.assertNotIn(secret_fixture, buf.getvalue())
            findings = json.loads(buf.getvalue())
            self.assertEqual([('checks_not_run', 'missing-section')],
                             [(f['section'], f['code']) for f in findings])

            null_body_event = root / 'null_body.json'
            null_body_event.write_text(json.dumps({'pull_request': {'body': None}}), encoding='utf-8')
            buf = io.StringIO()
            with contextlib.redirect_stdout(buf):
                self.assertEqual(1, pr_body.main(['--github-event', str(null_body_event)]))
            self.assertEqual(2, len(json.loads(buf.getvalue())))

            corrupt_event = root / 'corrupt.json'
            corrupt_event.write_text('{not-json', encoding='utf-8')
            buf = io.StringIO()
            with contextlib.redirect_stdout(buf):
                self.assertEqual(1, pr_body.main(['--github-event', str(corrupt_event)]))
            self.assertEqual('invalid-event-payload', json.loads(buf.getvalue())[0]['code'])

            buf = io.StringIO()
            with contextlib.redirect_stdout(buf):
                self.assertEqual(1, pr_body.main(['--file', str(PR_TEMPLATE)]))
            self.assertEqual(2, len(json.loads(buf.getvalue())))


class PrBodyWorkflowContractTest(unittest.TestCase):
    def test_workflow_triggers_on_pr_edit_with_read_only_safe_invocation(self):
        raw = WORKFLOW_PATH.read_bytes()
        self.assertNotIn(b'\r', raw)
        text = raw.decode('utf-8')
        for lineno, line in enumerate(text.splitlines(), 1):
            self.assertFalse(line.endswith((' ', '\t')), f'workflow line {lineno} has trailing whitespace')

        self.assertIn('pull_request:', text)
        for event_type in ('opened', 'edited', 'reopened', 'synchronize', 'ready_for_review'):
            self.assertIn(event_type, text)
        self.assertNotIn('pull_request_target', text)
        self.assertIn('permissions:\n  contents: read\n', text)
        self.assertNotIn('contents: write', text)
        self.assertNotIn('secrets.', text)
        self.assertIn('python3 scripts/checks/pr_body.py --github-event "$GITHUB_EVENT_PATH"', text)

        # Ensure no GitHub Actions expression interpolation enters shell `run:` commands.
        for match in re.finditer(r'(?m)^        run:(.*(?:\n          .*)*)', text):
            self.assertNotIn('${{', match.group(0))

        if importlib.util.find_spec('yaml') is not None:
            import yaml
            parsed = yaml.safe_load(text)
            self.assertIsInstance(parsed, dict)


if __name__ == '__main__':
    unittest.main()
