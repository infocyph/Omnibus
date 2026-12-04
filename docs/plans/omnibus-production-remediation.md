# Omnibus production remediation and release qualification

Status: OPEN — B00 initial audit and tracker; implementation and qualification pending.
Baseline: main `ae60cb2701d97103ba8452c9f51e11b7aebe515a`; latest published Omnibus 3.0.3 (2026-11-02).
Release target: undecided until compatibility and defect ownership are established. No publication or automatic merge.

## Inputs and evidence

- [Production feedback MSG-OM-001–004](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/omnibus.md) (blob 47bc7625e9a543ca73704a3c35f95a6a3893ab06).
- [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md) (blob c1f68be02b22a4d3377b7be91f563b12e7f68955); follow EXEC-01–03 throughout.
- [Foundation FND-005](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/foundation.md): shared investigation, not a confirmed standalone Omnibus defect.
- [Main CI 46230111454](https://github.com/infocyph/Omnibus/actions/runs/46230111454), 2026-11-29: 14 success, two failures, one expected release skip. [8.4 analysis](https://github.com/infocyph/Omnibus/actions/runs/46230111454/job/141243857259), [8.5 analysis](https://github.com/infocyph/Omnibus/actions/runs/46230111454/job/141243857238): each reports 285 PHPStan errors, 1931 Psalm errors and 420 additional Psalm issues. Do not sum duplicate matrix findings as unique defects. Psalm 7.24.0, PHPStan 2.3.7, PHPForge c04e4e6. Same Omnibus revision passed [November 2 CI](https://github.com/infocyph/Omnibus/actions/runs/41434260885) and [matched performance](https://github.com/infocyph/Omnibus/actions/runs/41434260448); November 8/15/22/29 scheduled standards runs failed. Dependency/tool drift is a hypothesis pending exact resolver comparison.
- Tree inventory: 163 source, 57 test, 14 benchmark, 23 docs and 3 example files. Complete tree enumerated; selected high-risk source, documentation, workflows and test excerpts reviewed. Exhaustive per-file inspection and fresh execution are pending; do not claim full audit or defect-free status.

## Initial source findings and ownership

| Area | Observation / risk | Required evidence |
| --- | --- | --- |
| MSG-OM-001 | AfterCommitDispatcher delegates to its injected DBLayer Connection::afterCommit; DBLayerTransport::send inserts using its own injected Connection. Existing DBLayerAfterCommitTest exercises outer and nested rollback, callback order, DB/non-DB dispatch and request context. A different provider connection could escape the caller transaction; a callback alone is not a crash-safe outbox. | Trace actual relay/provider connection, transaction level, callbacks and package inventory. Same vs different connection controls; no queue side effect on rollback, durable outbox replay, SIGKILL before/after publish and idempotent effects. Assign Foundation/DBLayer vs Omnibus ownership based on reproduction. |
| MSG-OM-002 | BrokerTransport delegates native settlement to BrokerBackend; AMQP/SQS are provider-neutral interfaces. Playground owns direct backend adapter. Historical TLS fixture fixed, representative quorum leader lane confirmed 12 ready/0 unacked then 13 exact deliveries. | Positive native controls, follower/leader/minority recovery, TLS settlement, receipts/attempts/identity and durable effects. No blind republish. |
| MSG-OM-003 | BrokerTransport checks batch/delay capabilities, but broker receipt and payload identity must be tested against provider delivery metadata. Consumer terminal failure currently prefers decoded stamp for failure identity; verify mismatched/missing stamp behavior and malformed receipt handling. FailureManager deliberately retains uncertain send claims; validate expiry and replay without duplicate domain effect. | Real broker before/after fault evidence; SQS visibility/FIFO/DLQ, delayed scheduling, uncertain ack/publish, stale receipt and poison behavior. Historical GridFS/order fixture failure is not established library defect. |
| MSG-OM-004 | MessageBus/EventDispatcher, explicit route/handler maps, JSON bounds, DB atomic workflow settlement, Redis Lua, CacheLayer detached leases and optional Runwire binding provide existing architecture. UniqueSender acquires before send; investigate known pre-send rejection vs uncertain publish and lease expiry. | Regression matrix for all declared capabilities; preserve direct core path, no new framework dependencies or provider SDK duplication. |
| Tooling | 8.5 Psalm diagnostic categories include InternalMethod 484, InternalClass 406, MissingThrowsDocblock 385, MissingOverrideAttribute 286, InvalidOperand 101, InternalProperty 53, EmptyArrayAccess 40; test-only root namespace diagnostics dominate, but production source findings exist. | Reproduce with current PHPForge and correct Pest binding/type contracts first. No blanket suppression, baselines or custom override to hide findings. |
| Structural | Largest source areas include DBLayerWorkflowStore (~635 lines), DBLayerTransport, RedisTransport, RunwireBinding, NativeWorkerPoolBackend and QueueSchema. Size is a review trigger, not automatic defect. | Cohesion/ownership, hot call hops, type/file and complexity counts, measurable end-to-end budgets; no speculative class splitting or consolidation. |

## Proposed execution order

One logical batch = one commit; if a batch must be subdivided use Bxx.1 etc with 50–100 analyzer findings (deduplicated across runtimes, prioritize common causes), each with evidence and exact revision. Use GitHub-hosted Actions only. Update this tracker in each commit. Review remaining full source/test/doc files by area before changing them. Continue rolling through actionable batches; never claim green before hosted evidence.

| Batch | Scope and acceptance | Status |
| --- | --- | --- |
| B00 | Initial review, baseline, source inventory, handoff mapping, tracker and PR. | Initial review recorded; exhaustive inspection pending |
| B01 | Resolve and review latest stable dependencies: UID 6.0.2, CacheLayer 4.2, DBLayer 6.2, Runwire 4.0.1 (latest GitHub releases on 2026-12-04). Check exact Packagist constraints and API changes; keep PHPForge main, PSR clock/event contracts. Runwire 4 major boundary needs explicit compatibility decision; PR #20 exists. Align optional suggestions, examples, consumer install and dependency-only performance baseline. | Hosted QA, examples, clean install and archive passed at B03.2 |
| B02 | CI alignment: PHP 8.4/8.5/8.6 where supported, ubuntu-latest, concurrency cancel, release/schedule/PR semantics, clean install and dependency inventories; preserve meaningful tests and existing acceptance. | Three-version hosted matrix verified at B03.2 |
| B03 | PHPStan root causes: source/fixtures, templates, callable contracts, Pest inference and dependency changes; resolve remaining findings in sub-batches. | Verified: PHPStan zero at B04.1 |
| B04 | Psalm production-source contract backlog: overrides, throws, types, optional extension requirements, true taint/ownership findings. | In progress |
| B05 | Psalm test/fixture/benchmark backlog: Pest test-case binding, internal visibility, closure/reference and iterable shapes; maintain assertions. Resolve every actionable error; track other issues separately. | Pending |
| B06 | MSG-OM-001/A: standalone DB transaction rollback, commit, nested savepoints, same/different connection and writer affinity; compare Foundation relay and DBLayer ownership. | Pending |
| B07 | MSG-OM-001/A: durable outbox recovery, retry and SIGKILL controls, no duplicate business effect; hand off verified external defects without editing other repositories. | Pending |
| B08 | MSG-OM-002/B: native AMQP TLS, quorum leader/follower/minority and settlement recovery; use real adapter controls and preserve identity/attempts. | Pending |
| B09 | MSG-OM-003/B: SQS FIFO/visibility/DLQ, uncertain acknowledgements and publication, provider delays and unsupported capabilities; fix only confirmed Omnibus defects. | Pending |
| B10 | MSG-OM-003–004/C: queue identity/receipt, serialization limits, poison payload, terminal failure/retry and delayed delivery; DB/Redis/Valkey/in-memory and supported provider contracts. | Pending |
| B11 | MSG-OM-004/C: workflows, batches/chains, claims, atomic shared connection and cross-store recovery, concurrent settlement; scheduled messages and broadcasts. | Pending |
| B12 | MSG-OM-004/C: uniqueness, overlap, rate/circuit policies, detached lease ownership, TTLs, cancellation, worker/pool shutdown and restart; Runwire host/standalone and portable core. | Pending |
| B13 | All 13 PHPForge engineering families: finish full file review, remediate measured/confirmed issues, preserve public contracts, reduce unnecessary abstractions and hot-path work only with evidence. | Pending |
| B14 | Full hosted QA/analysis/security/docs/packed-consumer and real service matrix, all supported PHP versions; strict Sphinx, migration notes, README, archive boundaries. | Pending |
| B15 | Final matched release performance and soak, dependency-only baseline, actual successful RPM, p95/p99, memory, failure/duplicate counts, all existing budgets; published-package playground qualification after upstream releases as appropriate. | Pending |
| B16 | Final release readiness, compare baseline and candidate, reconcile all findings and PR reviews, update documentation and remove temporary planning artifacts only when release decision is authorized. No merge/tag/publish. | Pending |

## PHPForge ruling tracker (EXEC-01)

| Rule family | Ruling and boundary | Evidence / status |
| --- | --- | --- |
| CORE-01/02 | Preserve framework independence, ownership, public behavior and correctness before throughput. | Existing ownership documented; source audit and compatibility decision pending. |
| FLOW-01–12 | Correct root causes, use existing gates, sequential writes, dedup and bounded logs; no skips, baselines, custom overrides or weakened checks. | CI logs recorded; remediation and fresh CI pending. |
| PERF-01–07 | Measure matched successful application RPM, dependency-only comparison, representative worker latency and resource budgets. | Historical pass only; candidate performance pending. |
| COMPAT-01–05 | Strict types, supported runtime/API, PSR boundaries and current docs. | Composer/CI reviewed; Runwire 4 and PHP 8.6 pending. |
| TYPE-01/02 | Validate dynamic data, honest exceptions/return contracts, correct narrow handling. | Analyzer and broker/codec tests pending. |
| STRUCT-01–17 | Cohesion, type/file count, call-hop and public capability budget; keep meaningful interfaces. | Large files inventoried; full structural review pending. |
| REQUEST-01–05 | Direct sync path, lazy integrations, bounded safe serialization. HTTP body handling only where actual host boundary exists. | MessageBus/codec inspected; full regression pending. |
| MEM-01–09 | Bounded batches, memory, collections and worker state. | Existing queue/workflow limits observed; soak and structural review pending. |
| SEC-01–10 | Receipt/identity validation, safe payload codec, clock/lease ownership, sensitive diagnostic handling. OTP/password/HMAC changes not in scope unless actual usage identified. | Boundary investigation and security checks pending. |
| DATA-01–07 | Writer affinity, transaction ownership, SQL binding budgets, cache leases, uncertain remote I/O. | DB/Redis/broker interfaces and existing CI reviewed; native controls pending. |
| OBS-01–04 | Telemetry/logging opt-in, stable events, no sensitive payload leakage. | Full telemetry review and failure regressions pending. |
| CONFIG-01–06 | Minimal stable dependencies, no revision pins or vendor edits, explicit adapters, deterministic loading, archive hygiene. | Composer reviewed; modernized constraints/consumer archive pending. |
| OPS-01–12 | Bounded worker lifecycle, process-bound resources post-fork, SIGKILL/idempotency, hosted production parity and release identity. | Existing architecture reviewed; lifecycle/soak/release proof pending. |

## Release gate

All applicable blocking rules have verified evidence against the final candidate SHA; all mandatory CI green; no unresolved confirmed defects, unresolved review threads or unsupported silent behavior changes. Keep production feedback MSG-OM-001–004 open until evidence classifies each; fixture/provider findings are not Omnibus defects without standalone proof. Preserve the playground frozen 2177 routine tuples and two native gRPC modes; add justified regressions only. No exactly-once delivery claim across systems; prove idempotent durable effects. No local/manual execution in this effort. Record external blockers explicitly rather than weakening checks.

## Execution log

- 2026-12-04 B00: tree inventory, selected source/docs/test excerpts, Composer, both workflows, production feedback and failed analysis logs reviewed. No runtime source change, dependencies not changed, no fresh hosted CI or full per-file audit claimed. New branch based on recorded main SHA.

- B01: raised Composer floors to UID 6.0.2, CacheLayer 4.2, DBLayer 6.2 and Runwire 4.0.1; aligned active installation examples, optional adapter consumer and dependency-only benchmark. Updated documentation tool floors using PyPI release metadata. PSR constraints already current. Existing historical upgrade and certification records retained. Runwire major migration, resolver and strict Sphinx verification pending on hosted CI.

- B02: inherit PHPForge PHP 8.4/8.5/8.6 matrix, add PHP 8.6 to examples, enable workflow dispatch and concurrency cancellation, update setup-python and upload-artifact to v7. Retain minimum-runtime consumer and matched benchmark lanes; no gates weakened.

- B01.1: B02 run 47295298198 passed examples on 8.4/8.5/8.6, replica affinity, clean install, strict Sphinx, archive/FPM/optional adapters and regular benchmarks. All six QA jobs failed; inspected failures show stale literal dependency floors in CoreRuntimeIndependenceTest, not missing optional adapters. Updated all four assertions, preserving independence checks, and aligned the unreleased upgrade section. Fresh QA pending. PHP 8.5 analysis reported 285 PHPStan and 2117 Psalm errors (419 other issues); B03 proceeds from this new baseline.

- B03.1: target 56 PHPStan diagnostics in release-acceptance.php from B02 PHP 8.5 analysis job 144913544526. Validate decoded JSON, environment, workload, latency, resource and metadata values before use; retain seven matched trials, all correctness checks and existing budgets. Reuse validated warm-c4 values instead of rescanning untyped data; emit explicit metric shapes. Additional malformed input regressions included; hosted results pending.

- B03.2: target 41 historical PHPStan diagnostics in release-acceptance-selftest.php. Generate typed fixtures directly, retain all rejection and budget scenarios including B03.1 additions, validate report structure before nested access and declare validator process execution impure. No assertion removed. CI pending.

- B03.3: B03.2 CI 47296322964 PHP 8.5 analysis (job 144916937612) reduced PHPStan from 285 to 186, Psalm from 2117 to 2109, other issues from 419 to 305; matched validator self-test passed. Target 56 reported PHPStan diagnostics in release.php, db-contention.php and both executable examples, plus one remaining validator PHPStan and related Psalm arithmetic/cleanup diagnostics. Validate child/host evidence and counts, retain exact example effects/context checks, use PHP 8.4+ HTTP response header functions, preserve benchmark workload and budgets. Fresh hosted verification pending.

- B03.3.1: hosted run 47296891935 at ab4fc53 reduced PHPStan to 131 (154 below initial 285), Psalm to 2098 (269 other issues). Regular benchmarks, examples, replica affinity, archive and Sphinx passed; six QA jobs failed on one Pint file, examples/runwire-forwarding.php, while Pest and remaining quality tools passed. Correct import order and constructor formatting; no gate or assertion changes. Fresh CI pending.

- B03.4: fc824a1 hosted run 47297497760 restored all six QA jobs; PHPStan 131, Psalm 2098, other issues 269. Target 55 PHPStan diagnostics across DBLayerTransportTest, RunwireContextBindingTest, SerializationTest, HandlerInvokerTest and TestSerializer. Preserve negative runtime validation tests via dynamic construction, enforce fixture string types, use explicit observed state, typed transaction counts, validated child status, and meaningful message/context assertions. No suppression or production API weakening. Hosted verification pending.

- B03.5: B03.4 hosted PHP 8.5 analysis (run 47298414368, job 144923655881) reduced PHPStan 131 to 84; Psalm 2120 errors, 246 other issues. QA failed on four unused middleware callback parameter warnings, not the Pest execution. Add explicit PHPUnit TestCase binding for Feature, Integration, Package and Unit suites in tests/Pest.php, using existing PHPForge Pest-aware Psalm plugin; no new package/config override. Restore explicit unused-parameter consumption in middleware short-circuit tests without invoking them. Re-establish fresh analyzer baseline before individual Psalm fixes.

- B03.6: B03.5 run 47298882409 restored six QA passes; matched performance 47298881830 passed. PHPStan 84, Psalm 2117 (246 additional issues); Pest bootstrap alone reduced Psalm by three, not the internal-access root cause. Target the historical PHPStan findings in 25 test/fixture files; validate child status, decoded counters, transaction/host state and message types, preserve deliberately invalid runtime tests, replace tautological checks with meaningful assertions, and bound stubborn-child fixture fallback. No production API change or suppression. Hosted verification pending; benchmark diagnostics and deliberately malformed broker return fixture remain for next batch.

- B03.7: B03.6 analysis job 145097266220 confirms PHPStan 84 → 18 (66 net), Psalm 2136, other issues 243. Five QA matrix jobs passed when inspected; sixth pending. Target remaining 18 PHPStan diagnostics: benchmark input/result validation, process sampling complexity, typed worker exit status, strict CPU/SQL evidence; fix reflective negative constructor positional call, simplify integration configuration and exercise malformed broker response via PHPUnit stub (no production contract weakening). Hosted verification pending. Smaller tail batch deliberately below 50 because only 18 remain.

- B04.1 (including B03 residual): B03.7 PHP 8.4 hosted analysis job 145098930959 reduced PHPStan 18 → 2; Psalm 2134, other issues 234. Both residual PHPStan diagnostics concern untyped getrusage data; validate required CPU counters and preserve measurement. Add 64 explicit Override attributes on verified WorkflowStore and FailureStore implementations (6 classes; no behavior/API change). Psalm 7.15+ treats unshipped/autoload-dev classes as internal (https://psalm.dev/articles/psalm-7-15); 981 InternalClass/Method/Property reports grouped across root-namespace tests at B03.6. Pest bootstrap does not change that package boundary. Investigate correct test namespace ownership with a focused pilot; no fixture export or broad suppressions. Hosted verification pending.

- B04.2: B04.1 run 47350196508 confirmed PHPStan passed, Psalm 2071 errors (232 additional), six QA jobs green. Matched run 47350195838 failed baseline RPM CV 2.28% vs 2%; candidate unbound and bound RPM deltas -0.326% and 2.660% respectively remained within 2%/3% budgets. No budget change. Add 56 verified Override attributes in nine transport and codec implementations. No behavioral changes; hosted verification pending.

- B04.3: B04.2 hosted analysis job 145134901802 confirms PHPStan zero, Psalm 2015 (56 net reduction), 232 additional issues. PHP 8.6 regular benchmark job 145134901502 failed because memory.growth_mb was negative when RSS decreased; report nonnegative growth while retaining signed raw process-sampler delta. Existing matched validator already clamps growth and no budgets changed. Pilot namespace ownership correction in SerializationTest (70 historical internal-access reports): place test in Infocyph\\Omnibus\\Tests\\Unit, explicitly import native classes, preserve all cases and local helper. No fixture export, analyzer configuration or suppression. Verify namespace impact and QA before expanding.

- B04.4: B04.3 hosted analysis job 145136529539 verified PHPStan zero, Psalm 1944 (71 net reduction), all 70 historical SerializationTest internal diagnostics cleared by namespace ownership; three regular benchmark jobs pass. Declare remaining 30 production overrides and 32 fixture overrides (62 total); no behavior changes. Continue namespace expansion after pilot QA evidence. Hosted verification pending.
