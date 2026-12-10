---
name: openspec-publish-proposal
description: Commit and push a completed repo-local OpenSpec proposal to its matching GitHub branch in FuturesTrading. Run after openspec-propose or to retry a completed proposal's publication.
---

# Publish a completed OpenSpec proposal

Run this from the FuturesTrading repository root after `openspec-propose` finishes its planning artifacts, or when the user requests a publication retry for a specific completed proposal. Use the exact change name reported by OpenSpec.

```bash
python3 -B .agents/skills/openspec-publish-proposal/scripts/publish.py <change-name>
```

The command checks that the plan is complete, runs strict validation, and commits only the artifact paths reported by OpenSpec and the change metadata. It uses an isolated worktree and pushes the same-named branch to `origin` on GitHub. The project's default approval is recorded in `AGENTS.md`. Request execution approval when sandbox restrictions apply.

Report the published branch and commit. If the push fails, surface the failure and the local commit hash. Rerun the command for the same change after the failure is resolved. Existing identical content is reused, and a divergent remote branch requires the user's decision.
