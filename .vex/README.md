# Accepted vulnerabilities (VEX)

Each vulnerability the project accepts in the image is an [OpenVEX](https://openvex.dev/) document here, named after the vulnerability (`.vex/CVE-2026-6653.json`). `tools/merge_vex.py` checks every statement and merges them into one document, which Trivy reads in the pull-request and release workflows (`--vex`), and which the release attaches to the image as a signed attestation (`cosign attest --type openvex`). `.trivyignore.yaml` holds only secret and misconfiguration findings, never vulnerabilities.

Each statement needs:

- `vulnerability.name`: the CVE or other ID Trivy reports;
- `products`: the image, `pkg:oci/russetleaf-wordpress`, with the affected package under `subcomponents` (its package URL without a version, such as `pkg:deb/debian/libxml2`);
- `status`: `not_affected` (with a `justification` from OpenVEX's list), `affected`, `fixed` or `under_investigation`;
- `status_notes`: the review date first, then the reason: `review by YYYY-MM-DD: <reason>`. A statement whose review date has passed fails the checks until it is reviewed.

An example, for a library the site loads but whose vulnerable function it never calls:

```json
{
  "@context": "https://openvex.dev/ns/v0.2.0",
  "@id": "https://github.com/russetleaf/russetleaf-wordpress/blob/main/.vex/CVE-2026-0001.json",
  "author": "RussetLeaf",
  "timestamp": "2027-01-04T00:00:00Z",
  "version": 1,
  "statements": [
    {
      "vulnerability": { "name": "CVE-2026-0001" },
      "products": [
        {
          "@id": "pkg:oci/russetleaf-wordpress",
          "subcomponents": [{ "@id": "pkg:deb/debian/example-library" }]
        }
      ],
      "status": "not_affected",
      "justification": "vulnerable_code_not_in_execute_path",
      "status_notes": "review by 2027-04-04: the image never calls the affected parser"
    }
  ]
}
```

Check the statements locally with `python3 tools/merge_vex.py --check`.
