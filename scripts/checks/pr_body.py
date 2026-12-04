#!/usr/bin/env python3
"""Validate required Pull Request description sections without echoing PR content."""
import argparse
import json
from pathlib import Path
import re

FENCE_RE = re.compile(r'^\s*(`{3,}|~{3,})')
HEADING_RE = re.compile(r'^\s{0,3}(#{1,6})\s+(.+?)\s*#*\s*$')
REQUIRED_SUFFIX_RE = re.compile(r'(?:\s*[（(]\s*(?:必填|必须填写)\s*[）)])*\s*[:：]?\s*$')
COMMENT_RE = re.compile(r'<!--.*?-->', re.DOTALL)
HRULE_RE = re.compile(r'^(?:[-*_]\s*){3,}$')
LIST_PREFIX_RE = re.compile(r'^(?:>\s*)*(?:(?:[-*+]|\d+[.)])\s*(?:\[[ xX]\]\s*)?)?')

PLACEHOLDERS = {
    'todo',
    'tbd',
    '待补',
    '待补充',
    '待填',
    '待填写',
    '...',
    '…',
    '-',
    '--',
    '---',
}

REQUIRED_SECTIONS = (
    (
        'checks_run',
        '跑过的检查',
        frozenset({'跑过的检查'}),
        'PR 描述缺少必填区段“跑过的检查”（例如：## 跑过的检查（必填））。',
        'PR 描述中的“跑过的检查”区段为空或仅含占位内容，请逐项列出本轮实际执行的检查与结果。',
    ),
    (
        'checks_not_run',
        '没跑的检查',
        frozenset({'没跑的检查', '未跑的检查'}),
        'PR 描述缺少必填区段“没跑的检查”（例如：## 没跑的检查（必填））。',
        'PR 描述中的“没跑的检查”区段为空或仅含占位内容，请逐项列出未执行项并写明“未跑”。',
    ),
)


def _normalize_heading(raw_title):
    cleaned = COMMENT_RE.sub('', raw_title).strip()
    cleaned = REQUIRED_SUFFIX_RE.sub('', cleaned).strip()
    return re.sub(r'\s+', ' ', cleaned)


def _extract_sections(body):
    """Return mapping of canonical section key -> list of body lines."""
    sections = {}
    in_fence = False
    fence_char = ''
    fence_len = 0
    active_key = None
    active_level = None

    for line in body.splitlines():
        fence_match = FENCE_RE.match(line)
        if fence_match:
            marker = fence_match.group(1)
            if not in_fence:
                in_fence = True
                fence_char = marker[0]
                fence_len = len(marker)
            elif (marker[0] == fence_char
                  and len(marker) >= fence_len
                  and not line[fence_match.end():].strip()):
                in_fence = False
                fence_char = ''
                fence_len = 0
            if active_key is not None:
                sections[active_key].append(line)
            continue

        if not in_fence:
            heading_match = HEADING_RE.match(line)
            if heading_match:
                level = len(heading_match.group(1))
                title = _normalize_heading(heading_match.group(2))
                matched_key = None
                if level in (2, 3):
                    for key, _label, aliases, _missing, _empty in REQUIRED_SECTIONS:
                        if title in aliases:
                            matched_key = key
                            break

                if matched_key is not None:
                    active_key = matched_key
                    active_level = level
                    sections.setdefault(matched_key, [])
                    continue

                if active_key is not None and level <= active_level:
                    active_key = None
                    active_level = None
                    continue

        if active_key is not None:
            sections[active_key].append(line)

    return sections


def _has_substantive_content(lines):
    cleaned = COMMENT_RE.sub('', '\n'.join(lines))
    for raw_line in cleaned.splitlines():
        line = raw_line.strip()
        if not line or HRULE_RE.match(line):
            continue
        # Strip leading markdown blockquote/list/checkbox markers repeatedly.
        prev = None
        while prev != line:
            prev = line
            line = LIST_PREFIX_RE.sub('', line).strip()
        if not line:
            continue
        if line.casefold() in PLACEHOLDERS:
            continue
        return True
    return False


def validate_pr_body(body):
    """Validate that required PR check sections exist and have non-placeholder content."""
    text = body if isinstance(body, str) else ''
    sections = _extract_sections(text)
    findings = []

    for key, label, _aliases, missing_msg, empty_msg in REQUIRED_SECTIONS:
        if key not in sections:
            findings.append({
                'section': key,
                'label': label,
                'code': 'missing-section',
                'message': missing_msg,
            })
        elif not _has_substantive_content(sections[key]):
            findings.append({
                'section': key,
                'label': label,
                'code': 'empty-section',
                'message': empty_msg,
            })

    return findings


def validate_github_event_file(path):
    """Read a GitHub Actions pull_request event payload file and validate its PR body."""
    try:
        payload = json.loads(Path(path).read_text(encoding='utf-8'))
    except (OSError, UnicodeError, json.JSONDecodeError):
        return [{
            'section': 'event',
            'label': 'GitHub Event',
            'code': 'invalid-event-payload',
            'message': '无法读取或解析 GitHub 事件载荷文件。',
        }]

    if not isinstance(payload, dict) or not isinstance(payload.get('pull_request'), dict):
        return [{
            'section': 'event',
            'label': 'GitHub Event',
            'code': 'missing-pull-request',
            'message': '事件载荷中缺少 pull_request 对象。',
        }]

    return validate_pr_body(payload['pull_request'].get('body'))


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument('--file', type=Path, help='Markdown file containing the PR description body')
    group.add_argument('--github-event', type=Path, help='Path to GITHUB_EVENT_PATH JSON payload')
    args = parser.parse_args(argv)

    if args.github_event is not None:
        findings = validate_github_event_file(args.github_event)
    else:
        try:
            body = args.file.read_text(encoding='utf-8')
        except (OSError, UnicodeError):
            findings = [{
                'section': 'file',
                'label': 'PR Body File',
                'code': 'unreadable-file',
                'message': '无法读取 PR 描述文件。',
            }]
        else:
            findings = validate_pr_body(body)

    print(json.dumps(findings, ensure_ascii=False, indent=2))
    return 1 if findings else 0


if __name__ == '__main__':
    raise SystemExit(main())
