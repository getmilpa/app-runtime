# Changelog


## [0.221.2](https://github.com/getmilpa/app-runtime/compare/v0.248.0...v0.221.2) (2026-12-22)


### ⚠ BREAKING CHANGES

* three things stop working on purpose. (1) A token minted with no scopes no longer opens anything a scope guards, at the terminal, over `coa mcp`, in `coa shell`, in `coa chat` or on the agent's leg: revoke it and mint one that names its scopes — `token:new --actor=<who> --scopes='["<scope>"]' --sign`; `*`, asked for by name, still grants every one. (2) In `coa shell` and `coa chat` a presented token is held to the scopes each operation declares: a token that drives the chat needs `agent:run`, and `agent:answer` to answer what a turn stops to ask — mint one that holds them. (3) `identity:invite`, `token:new`, `token:list` and `token:revoke` refuse a flag they do not declare and a word given with no flag: say the declared flag (`--scopes=…`) and drop what the operation never took (`--expires=…`; tokens have no expiry).
* a capability built in the house is in works — a seat holds `plugins.<X>:write`, and no seat uses its verbs — or admitted, never both. An admission now takes that permit from every seat. A house that admitted a capability while a seat still held its permit — every house that built and admitted on 0.213.0 — finds that capability in works after updating: its verbs are refused to every seat, the refusal and `identity:seats` say why, and one admission of any of its scopes closes the permit and puts them back. Changing an admitted capability afterwards takes a person's grant over the existing plugin, which suspends what was admitted until it is admitted again. Nothing is migrated.
* a session is offered only the tools whoever runs it can call: the ones none of whose declared scopes its caller holds are named in one line at the end of the system prompt instead of being sent with their contracts. A seat is still offered the verbs of a capability built in the house, admitted or not. A stalled session keeps its offer — the gate refuses a read instead of the read leaving the offer. And with milpa/ai-gateway 0.42.0 or later, whose loop tells its caller, a call to something that was not offered is kept in the session's log as a refused `session.tool_called` whose result says `not_offered`; with an older gateway nothing is kept. Whatever counted the tools of a `session.model_called`, expected a stalled offer to shrink, or read every refused call as one the door judged, has to follow.
* after a person says yes to a question the house asked about a call, the seat's next leg runs that call — also when the call lands — and the session no longer makes it again. In a seat's session the two questions about a call end with «If you say yes, the house runs it.», the notice after an admission says «that same call can run now», and the fact `session.call_resumed` can carry {question, asked, answered} instead of {seq, granted}: whatever matches a question's whole text, or reads `seq`/`granted` from that fact without checking, has to follow.
* for a seat — a key the house enrolled — a verb of a capability built in the house (a plugin under its own `src/Plugins/`) runs only if a person admitted it with the contract it has today. A seat that ran such verbs by a word typed into its scopes, by a word every seat holds, or by none, is refused until then; nothing is migrated. The refusal says so, `identity:seats` lists what waits before a seat trips on it, and a person admits from Agent → Decisions (milpa/agent-workspace 0.90 or later) or with `identity:admit`. The terminal's operator, passkeys, tokens and the operations of packages are judged as before.
* **passkey:** passkey.origins is required whenever passkey.rpId is declared; PasskeyController, PasskeyIntentController, PasskeyIntentProof and PasskeyIntentAdmission::admit take a RelyingParty where they took the rpId string; assertions and registrations without UV or from an unlisted origin are refused; milpa/auth < 0.11 conflicts. See README, Upgrading.

### Features

* a broken promotion never strands the house (greenhouse 0506) ([#632](https://github.com/getmilpa/app-runtime/issues/632)) ([31fde28](https://github.com/getmilpa/app-runtime/commit/31fde280d1d98469700c3502cea99990a8adb3a3))
* a command the house hands a person carries the way to reach it ([#690](https://github.com/getmilpa/app-runtime/issues/690)) ([dbd6300](https://github.com/getmilpa/app-runtime/commit/dbd630073db304c78a53ca2262e8c0fced70336d))
* a contained house signs through the host, holding no key (decisions/0611) ([#789](https://github.com/getmilpa/app-runtime/issues/789)) ([ea1ea97](https://github.com/getmilpa/app-runtime/commit/ea1ea97172eabb373a39205fea9e660a792856e1))
* a declared endpoint's 401 names MILPA_AGENT_API_KEY; tokens say they are opaque ([#678](https://github.com/getmilpa/app-runtime/issues/678)) ([6964af1](https://github.com/getmilpa/app-runtime/commit/6964af1495d43fb0471e3a87f40fdd1cce491e7a))
* a declared screen mounts at a route, and a seat declares screens (greenhouse decisions/0570) ([#696](https://github.com/getmilpa/app-runtime/issues/696)) ([5cdf655](https://github.com/getmilpa/app-runtime/commit/5cdf6558702bc213c6771c293397aab836d14862))
* a grant resumes the call it was given for ([#712](https://github.com/getmilpa/app-runtime/issues/712)) ([90b5452](https://github.com/getmilpa/app-runtime/commit/90b545299b2314e495ba9a67f626f92362716b00))
* a house says whether it runs contained, and the doctor names what contains what an agent runs in it (greenhouse decisions/0607) ([#779](https://github.com/getmilpa/app-runtime/issues/779)) ([6206d57](https://github.com/getmilpa/app-runtime/commit/6206d57cc18e32fd0816029117e0ef8a8018b860))
* a leg is told what its session left half done — read from what landed, said after the conversation (greenhouse decisions/0604) ([#766](https://github.com/getmilpa/app-runtime/issues/766)) ([bf55455](https://github.com/getmilpa/app-runtime/commit/bf55455c3285fce5946c22886e42a05703656ec5))
* a person admits a scope of a built capability without waiting for a refusal, by the digest of what was read (greenhouse decisions/0597) ([#740](https://github.com/getmilpa/app-runtime/issues/740)) ([a359982](https://github.com/getmilpa/app-runtime/commit/a359982b342acc644be39adaa4bbada339a4a2f2))
* a person takes back one admission, and the ledger keeps who did (greenhouse decisions/0590) ([#744](https://github.com/getmilpa/app-runtime/issues/744)) ([a793183](https://github.com/getmilpa/app-runtime/commit/a793183b8e7f31e3c545c723459117123b88c1d2))
* a person's session is told whose decision it is, and a model is not handed a whole credential (greenhouse decisions/0609) ([#775](https://github.com/getmilpa/app-runtime/issues/775)) ([561d7a9](https://github.com/getmilpa/app-runtime/commit/561d7a982f34fbe2f110822deca81b40ca2ef23c))
* a session is offered what its seat can call, and its offer does not move inside a leg (greenhouse decisions/0601) ([e1b48f6](https://github.com/getmilpa/app-runtime/commit/e1b48f669073e0e678e7df2aa5d183311068ac75))
* a verb of a capability built in the house runs for a seat only if a person admitted it (greenhouse decisions/0590) ([e209335](https://github.com/getmilpa/app-runtime/commit/e2093357ea51d84f97f65f00eb2def260a9b65ba))
* add caller-owned finite report tasks ([88da763](https://github.com/getmilpa/app-runtime/commit/88da76384285af1a9d5759c30fa59b5be5ef0f1f))
* add caller-owned finite report tasks (greenhouse E1248) ([c3e2282](https://github.com/getmilpa/app-runtime/commit/c3e228268900b4b6023766e80b7502ed54bd85d0))
* add ComponentWords v2, SafeThemeMorph operations, and Dynamic UI v2 primitives wiring ([#891](https://github.com/getmilpa/app-runtime/issues/891)) ([1b18d40](https://github.com/getmilpa/app-runtime/commit/1b18d40a7df8e3ad2796df018ab5025d0db71015))
* add milpa/filtered-queries to offline capability floor ([#873](https://github.com/getmilpa/app-runtime/issues/873)) ([6027072](https://github.com/getmilpa/app-runtime/commit/60270725cf7cd74abb702d527cb5103eb248f02b))
* add milpa/state-machine to offline capability floor ([#870](https://github.com/getmilpa/app-runtime/issues/870)) ([834e19d](https://github.com/getmilpa/app-runtime/commit/834e19d0d19455f016901472353ed960953ab4c8))
* add recipe:list, parent word re-validation, and composable UI trials ([#903](https://github.com/getmilpa/app-runtime/issues/903)) ([d249bf6](https://github.com/getmilpa/app-runtime/commit/d249bf6710dc98a08344f936409cb83f70ddbd69))
* admitting a built capability closes its building permit — in works or admitted, never both (greenhouse decisions/0590) ([e844e22](https://github.com/getmilpa/app-runtime/commit/e844e229f4054997a7ee8074d4f7d220dfa66231))
* after a pause for window or for steps the house goes on by itself, once, under a written cap (greenhouse decisions/0604) ([#769](https://github.com/getmilpa/app-runtime/issues/769)) ([ec9e462](https://github.com/getmilpa/app-runtime/commit/ec9e462df41cecdd7cb5ecce9320d2618a394ccf))
* **agent:** a promotion lands only the content a person said yes to (greenhouse decisions/0628) ([#830](https://github.com/getmilpa/app-runtime/issues/830)) ([febea18](https://github.com/getmilpa/app-runtime/commit/febea18d0c4b9b4232beb084075e8148987e7111))
* **agent:** a run holds its session's lease and records the window it obeys ([#636](https://github.com/getmilpa/app-runtime/issues/636)) ([45b2494](https://github.com/getmilpa/app-runtime/commit/45b2494e9f1ec5b3068c8fbc98785b85ecc81ba6))
* **agent:** a session the house verified answers a continue without a model call ([#654](https://github.com/getmilpa/app-runtime/issues/654)) ([c612f22](https://github.com/getmilpa/app-runtime/commit/c612f22a33d65d06b1dcd6227d8e7bc3130f5587))
* **agent:** acceptance follows the promotion ([#578](https://github.com/getmilpa/app-runtime/issues/578)) ([91375a5](https://github.com/getmilpa/app-runtime/commit/91375a58f07ec2ebf03ccc66e26f960b315a20e3))
* **agent:** an agent receipt covers answering its own session, never over MCP ([#675](https://github.com/getmilpa/app-runtime/issues/675)) ([48706c2](https://github.com/getmilpa/app-runtime/commit/48706c24b21165c5ebd234ccf9eac266b186661b))
* **agent:** an answer names what it was shown; the terminal shows what a promotion lands (greenhouse decisions/0628, 0633) ([#834](https://github.com/getmilpa/app-runtime/issues/834)) ([8fccc74](https://github.com/getmilpa/app-runtime/commit/8fccc74acb6ee3aa81821ab779a88db898059b23))
* **agent:** an AUTO leg takes its steps and its inherited window from the model's window ([#668](https://github.com/getmilpa/app-runtime/issues/668)) ([4b462da](https://github.com/getmilpa/app-runtime/commit/4b462dadd1a012c1bb09a0a23ee12d451d28465c))
* **agent:** an exhausted epilogue records the closure verdict ([#611](https://github.com/getmilpa/app-runtime/issues/611)) ([f88e95e](https://github.com/getmilpa/app-runtime/commit/f88e95ea491433c9015178848d993824f8e350f5))
* **agent:** configure Ollama reasoning effort ([91f922d](https://github.com/getmilpa/app-runtime/commit/91f922d293b1f9fe4edd0b9442ec4247991eabb3))
* **agent:** configure Ollama reasoning effort ([95641f8](https://github.com/getmilpa/app-runtime/commit/95641f8cdcd3b091ee81d351384e13308863827c))
* **agent:** govern staging resets ([#549](https://github.com/getmilpa/app-runtime/issues/549)) ([1d30641](https://github.com/getmilpa/app-runtime/commit/1d306410fcd041f598b6e8546ca6af503fb5c3ed))
* **agent:** one signature per sequence — legs and resumes cite the receipt ([#623](https://github.com/getmilpa/app-runtime/issues/623)) ([efa28a8](https://github.com/getmilpa/app-runtime/commit/efa28a8099ce43ab9ce8d121a6ca5da396f9b6d1))
* **agent:** the constitution reaches the agent ([#607](https://github.com/getmilpa/app-runtime/issues/607)) ([22138cd](https://github.com/getmilpa/app-runtime/commit/22138cdc372302cd995ed945eeab633e94f800aa))
* **agent:** the epilogue ([#593](https://github.com/getmilpa/app-runtime/issues/593)) ([1b17fcd](https://github.com/getmilpa/app-runtime/commit/1b17fcda258ddadab9787bb902c5a1854b663fc6))
* **agent:** the house derives closure for sessions without todos ([#609](https://github.com/getmilpa/app-runtime/issues/609)) ([993b97c](https://github.com/getmilpa/app-runtime/commit/993b97cc64cd7aa58ffa802e43d6f2045790776f))
* **agent:** the house observes the route a promotion landed (greenhouse 0494) ([#613](https://github.com/getmilpa/app-runtime/issues/613)) ([4115ff0](https://github.com/getmilpa/app-runtime/commit/4115ff0ad557b218a77c890cd43f2501b2cd8a79))
* **agent:** the resident observes a route on demand (route:observe) ([#677](https://github.com/getmilpa/app-runtime/issues/677)) ([a8cfc52](https://github.com/getmilpa/app-runtime/commit/a8cfc52d7d65aa4827159de1541404c975df95cb))
* allow disabling Authorization embedding in live boot HTML ([#899](https://github.com/getmilpa/app-runtime/issues/899)) ([adf3d44](https://github.com/getmilpa/app-runtime/commit/adf3d444bd6652c789e534c2119f612c2408268f))
* an agent's work in the domain runs in the house, confined to the state it declares ([#737](https://github.com/getmilpa/app-runtime/issues/737)) ([9eb598b](https://github.com/getmilpa/app-runtime/commit/9eb598bf7102e41a2309836ccb1f44fae9b9aa86))
* an edit on what the session itself brought into the house is not asked about (greenhouse decisions/0596) ([#745](https://github.com/getmilpa/app-runtime/issues/745)) ([f6ecc5e](https://github.com/getmilpa/app-runtime/commit/f6ecc5e35045367eff599673a47ea6cd87233696))
* **app-runtime:** add AppKernel unified boot/HTTP pipeline and wire dispatcher across all surfaces ([#884](https://github.com/getmilpa/app-runtime/issues/884)) ([e94ef8d](https://github.com/getmilpa/app-runtime/commit/e94ef8db6a680689a1a94f628ccf779cd8096d42))
* **app-runtime:** wire lazy capability defaults and preserve session write semantics ([#939](https://github.com/getmilpa/app-runtime/issues/939)) ([87d8d30](https://github.com/getmilpa/app-runtime/commit/87d8d308d87b627684d32eb6fc05c162308bf4df))
* apply a signed starter recipe in one invocation without requiring an agent ([#929](https://github.com/getmilpa/app-runtime/issues/929)) ([72c1a55](https://github.com/getmilpa/app-runtime/commit/72c1a55f5ee16ccc1cd9ad9a6adc87102345efff))
* **auth:** MCP and the terminal judge an operation's permission with the host's resolver ([#674](https://github.com/getmilpa/app-runtime/issues/674)) ([5d86aed](https://github.com/getmilpa/app-runtime/commit/5d86aed3407e792afcf444c06e18e74acdf69e8a))
* before it closes on a capability, the house runs it once in a trial — and what throws does not close (greenhouse decisions/0605) ([#767](https://github.com/getmilpa/app-runtime/issues/767)) ([943ed80](https://github.com/getmilpa/app-runtime/commit/943ed8011d5df9fe3a3f662d80c4527712c8ad74))
* **boot:** every writer of the house's definition boots a copy first ([#638](https://github.com/getmilpa/app-runtime/issues/638)) ([72128a6](https://github.com/getmilpa/app-runtime/commit/72128a65ebae7786d381f86a4766095cdd8a395b))
* bound discovery and preserve resident execution contracts ([2a4beac](https://github.com/getmilpa/app-runtime/commit/2a4beacdd8efae2fa3421eca0a76a17c383a5a03))
* **capabilities:** install dev-only capabilities with --dev, wire phpstan.neon, and keep multipart staging open in composable workspaces ([#877](https://github.com/getmilpa/app-runtime/issues/877)) ([79a3a1b](https://github.com/getmilpa/app-runtime/commit/79a3a1b3b36fbe25aa4a53eb8f11f96b618d8b96))
* **capabilities:** list four more offline opt-ins ([#960](https://github.com/getmilpa/app-runtime/issues/960)) ([63e42dd](https://github.com/getmilpa/app-runtime/commit/63e42dd4eda052068ebf329b2fe73b4a54d76a4d))
* **capabilities:** register milpa/forms and milpa/roadrunner on offline floor ([#880](https://github.com/getmilpa/app-runtime/issues/880)) ([d194072](https://github.com/getmilpa/app-runtime/commit/d194072dc4c1fc24c749f92d1eaaa3e20cede110))
* **capabilities:** register Ola 1 opt-in capabilities on the offline floor ([#875](https://github.com/getmilpa/app-runtime/issues/875)) ([e9aff0a](https://github.com/getmilpa/app-runtime/commit/e9aff0ada24dcc3d0e58ea30bc27607720ad1a3e))
* **capabilities:** register Wave 2 opt-in capabilities on the offline floor ([#879](https://github.com/getmilpa/app-runtime/issues/879)) ([de515b4](https://github.com/getmilpa/app-runtime/commit/de515b4115a6de58403a72ae687cc2b57814beef))
* **closure:** the house closes work planned with todos; a claim reads its stream once; a dying leg says so ([#631](https://github.com/getmilpa/app-runtime/issues/631)) ([2085d06](https://github.com/getmilpa/app-runtime/commit/2085d065c47c7f37d86121360353899e573c3c3f))
* **components:** a house learns a word ([#568](https://github.com/getmilpa/app-runtime/issues/568)) ([7c0853c](https://github.com/getmilpa/app-runtime/commit/7c0853c2a1ee0755a269ef7662a9d8674e987a93))
* configure local chat template thinking ([51e7b2e](https://github.com/getmilpa/app-runtime/commit/51e7b2e21f2eb77f39971effe01d3f8981a9150f))
* **console:** coa chat and coa shell know when their kernel went stale ([#645](https://github.com/getmilpa/app-runtime/issues/645)) ([106a402](https://github.com/getmilpa/app-runtime/commit/106a4024d3cc40d896f67640461c2ead989bd319))
* **console:** coa mcp and coa panel restart their kernel when the house changes ([#629](https://github.com/getmilpa/app-runtime/issues/629)) ([5b57cae](https://github.com/getmilpa/app-runtime/commit/5b57cae5a15cad4a4ac605a404108193decac056))
* **discoverability:** open SkillRegistry to milpa capability skills, harden CapabilityIndex with stability/marketplace@1, wire doctor warnings, and enrich house:context ([#888](https://github.com/getmilpa/app-runtime/issues/888)) ([53d72ce](https://github.com/getmilpa/app-runtime/commit/53d72ce0edcebd6d6b5576891165c770b71fcb48))
* emit full SafeThemeMorph HTML attributes for @milpa/design 0.10.0 ([#897](https://github.com/getmilpa/app-runtime/issues/897)) ([266c07a](https://github.com/getmilpa/app-runtime/commit/266c07aa5a82098b9a892af1f3ee119838d4ffec))
* expose maximum Ollama reasoning effort ([b7513f1](https://github.com/getmilpa/app-runtime/commit/b7513f17e7f236257730c84c3b2c6eb412793e24))
* **identity:** only the seat's line answers its session; a grant tells the session (greenhouse 0495) ([#616](https://github.com/getmilpa/app-runtime/issues/616)) ([2ec0bfd](https://github.com/getmilpa/app-runtime/commit/2ec0bfd9072b43d5a40b894795cec79eb337a8ed))
* **identity:** only the seat's line sets its goal, mode or next turn; agent:model declares its scope (greenhouse 0497) ([#619](https://github.com/getmilpa/app-runtime/issues/619)) ([4041682](https://github.com/getmilpa/app-runtime/commit/40416823259a598fed53e7e10a0e0ed45292820a))
* **identity:** the first passkey enters with the invitation of whoever opened the panel (greenhouse 0498) ([#620](https://github.com/getmilpa/app-runtime/issues/620)) ([e5440bf](https://github.com/getmilpa/app-runtime/commit/e5440bfbf031a2ac5fcf76ae7689ac8f85699dea))
* **identity:** the human who enrolled a seat grants the scope its refusal names ([#614](https://github.com/getmilpa/app-runtime/issues/614)) ([620ce75](https://github.com/getmilpa/app-runtime/commit/620ce75c16c0628287a45b86ad214967c164415b))
* **identity:** the resident takes its seat by signing the invitation of whoever answers for it (greenhouse 0499) ([#624](https://github.com/getmilpa/app-runtime/issues/624)) ([76586ed](https://github.com/getmilpa/app-runtime/commit/76586ed3fd002e3e495d708373cbbc27f2ce3824))
* infer scoped test plugin path from bound workspace or plugin option ([#864](https://github.com/getmilpa/app-runtime/issues/864)) ([4e05c92](https://github.com/getmilpa/app-runtime/commit/4e05c92e8fab2718214f2df97ca138791cc55e91))
* let residents report session-bound house debt ([128aa2f](https://github.com/getmilpa/app-runtime/commit/128aa2f61aa8272afec8cec05cdc6dc4a6bb23d7))
* let residents report session-bound house debt ([0f36e63](https://github.com/getmilpa/app-runtime/commit/0f36e6350ab31612d40ba30a873d57aa3982facf))
* **live:** wire all 20 built-in components, previews, renderTargets, nested layoutState/sources, and GovernedActionOperationInvoker ([#886](https://github.com/getmilpa/app-runtime/issues/886)) ([796198d](https://github.com/getmilpa/app-runtime/commit/796198df0522937e75b23eb45cc2ccf02c2fe30f))
* opening the works of a capability names, for that session, what is inside (greenhouse decisions/0602) ([#759](https://github.com/getmilpa/app-runtime/issues/759)) ([d8c0aa7](https://github.com/getmilpa/app-runtime/commit/d8c0aa7a335c21b3d0ab6601f6a0eb64611fdea2))
* opt in to v2 session writes with a fail-closed public setting ([#927](https://github.com/getmilpa/app-runtime/issues/927)) ([feb2e2f](https://github.com/getmilpa/app-runtime/commit/feb2e2f92bd7fef9539aefb721e6b3e38e781f81))
* **passkey:** every ceremony answers only to the house's declared origins and a verified user, and the ledgers are the container's ([#658](https://github.com/getmilpa/app-runtime/issues/658)) ([a877906](https://github.com/getmilpa/app-runtime/commit/a877906db53157d11bd49ddf14db2eb3b31ca379))
* **passkey:** the process that serves the house may name the origin it serves it on ([#663](https://github.com/getmilpa/app-runtime/issues/663)) ([22d1281](https://github.com/getmilpa/app-runtime/commit/22d12812f2dac9940e4bb6980d8a2ef56301f505))
* preserve projected session replay and report corrupt evidence ([#925](https://github.com/getmilpa/app-runtime/issues/925)) ([10d10ba](https://github.com/getmilpa/app-runtime/commit/10d10bac5ad32cee6836e30a48a5a6de2b51ba71))
* **promote:** boot the house as it would be before writing; a front controller's broken boot answers 503 ([#634](https://github.com/getmilpa/app-runtime/issues/634)) ([1fcb3af](https://github.com/getmilpa/app-runtime/commit/1fcb3af54f31f2c8cb08178c03aedd31ac745d9f))
* **proposals:** add append-only agent proposal channel (Wave E) and consolidate core support (Wave D) ([#889](https://github.com/getmilpa/app-runtime/issues/889)) ([23cdf85](https://github.com/getmilpa/app-runtime/commit/23cdf85e1c238e4c8965d83bdd7887103e4aae31))
* recover from attributed syntax rejections ([#497](https://github.com/getmilpa/app-runtime/issues/497)) ([fcd7636](https://github.com/getmilpa/app-runtime/commit/fcd763604903b49f34d0197dfaf17643c1f16ab3))
* recover reads from attributed static diagnostic findings ([#492](https://github.com/getmilpa/app-runtime/issues/492)) ([3e30a6a](https://github.com/getmilpa/app-runtime/commit/3e30a6a3226ceb2d294b15137909c3c1d14ae61b))
* repair recorded proposals through confined authoring trials ([#500](https://github.com/getmilpa/app-runtime/issues/500); Greenhouse 0819) ([daaa9c7](https://github.com/getmilpa/app-runtime/commit/daaa9c79d25865c72fd575691cc4dc331ed26bb9))
* **routes:** expose host scopes and count unobserved targets ([#957](https://github.com/getmilpa/app-runtime/issues/957)) ([f7ae64c](https://github.com/getmilpa/app-runtime/commit/f7ae64c0884886756866aa0251a28d1a3d42bf5b))
* rows are declared, and the house seeds them on promotion (greenhouse decisions/0574) ([#702](https://github.com/getmilpa/app-runtime/issues/702)) ([7c86ab5](https://github.com/getmilpa/app-runtime/commit/7c86ab56ecbc6f330ed12a59fb3502a220dfa4ec))
* **runtime:** share boot config and declare served passkey origins ([#963](https://github.com/getmilpa/app-runtime/issues/963)) ([87ab78f](https://github.com/getmilpa/app-runtime/commit/87ab78f3ec274b423491c639a4c8cdda7c514ec8))
* **screens:** a declared data-table may bind to an entity that is already public ([#562](https://github.com/getmilpa/app-runtime/issues/562)) ([bda0381](https://github.com/getmilpa/app-runtime/commit/bda0381650561bdcbcc39a0976ab7a00d08f3dab))
* **screens:** a number read live ([#595](https://github.com/getmilpa/app-runtime/issues/595)) ([d795333](https://github.com/getmilpa/app-runtime/commit/d7953330dab6a4361cdd5b42c0d4440efbed13eb))
* **screens:** a rehearsed screen is promoted like any other work ([#564](https://github.com/getmilpa/app-runtime/issues/564)) ([624e544](https://github.com/getmilpa/app-runtime/commit/624e5446b77134dc8a5ff96cd4600013595c15aa))
* **screens:** content binds to public entities, and a type binds by its contract ([#566](https://github.com/getmilpa/app-runtime/issues/566)) ([7e838cb](https://github.com/getmilpa/app-runtime/commit/7e838cb20059daffb372a5d5d1e0fdb5cb2a73c3))
* **sequence:** a paused run names the question it waits on (greenhouse decisions/0633) ([#835](https://github.com/getmilpa/app-runtime/issues/835)) ([7f2e0ef](https://github.com/getmilpa/app-runtime/commit/7f2e0ef13bcf0a9010534d563bf314217d5d070b))
* **serve:** coa serve answers with workers, so a long turn does not block the panel ([#627](https://github.com/getmilpa/app-runtime/issues/627)) ([00e8f5a](https://github.com/getmilpa/app-runtime/commit/00e8f5ae008865896f50cdbc8c6a1652cc6b8c38))
* **signer:** support TCP loopback endpoint descriptor for macOS Docker Desktop (greenhouse decisions/0646) ([#850](https://github.com/getmilpa/app-runtime/issues/850)) ([6d11f10](https://github.com/getmilpa/app-runtime/commit/6d11f103b0592b35445701f768ba723fb177d521))
* skills travel with the package that owns their tools ([#736](https://github.com/getmilpa/app-runtime/issues/736)) ([015eaee](https://github.com/getmilpa/app-runtime/commit/015eaee802f8882d493d11c18bf370e8d0643dc1))
* support composable authoring trials and chained-id capability exercise ([#854](https://github.com/getmilpa/app-runtime/issues/854)) ([5bc214e](https://github.com/getmilpa/app-runtime/commit/5bc214e489cbfb401b4a96d9d7976107ba645d0f))
* **support:** a kernel knows when it went stale; children of the house find PHP under FrankenPHP ([#626](https://github.com/getmilpa/app-runtime/issues/626)) ([557e33b](https://github.com/getmilpa/app-runtime/commit/557e33b669c1700d1bff8e947056144f8e859c46))
* the boot check of unapplied code runs as a trial (decisions/0607) ([#781](https://github.com/getmilpa/app-runtime/issues/781)) ([c0a46b5](https://github.com/getmilpa/app-runtime/commit/c0a46b5f71958eb03e779ec1ec88d197b83895ca))
* the house applies the verified trial of an operation a person admitted ([#731](https://github.com/getmilpa/app-runtime/issues/731)) ([f7d5452](https://github.com/getmilpa/app-runtime/commit/f7d545258000086d2797d851c0e088305cb23cd5))
* the house closes a session of work on the receipts of what it executed itself (greenhouse decisions/0599) ([#755](https://github.com/getmilpa/app-runtime/issues/755)) ([87a32d2](https://github.com/getmilpa/app-runtime/commit/87a32d2893f7aa71542db78a40e580786630309e))
* the house closes on a capability it saw declared whole (greenhouse decisions/0595) ([#741](https://github.com/getmilpa/app-runtime/issues/741)) ([e3079d1](https://github.com/getmilpa/app-runtime/commit/e3079d1ff3cda0338abe697e85290a0710552b1b))
* the house judges a standing grant before a seat's act (greenhouse decisions/0615) ([#797](https://github.com/getmilpa/app-runtime/issues/797)) ([8a4896e](https://github.com/getmilpa/app-runtime/commit/8a4896ea4d84d8307d9f4e370075494d6ea93ad5))
* the model's own output is redacted too (answer + recorded stream) ([#771](https://github.com/getmilpa/app-runtime/issues/771)) ([877906f](https://github.com/getmilpa/app-runtime/commit/877906f41ab5789d4c8c14be913959f83169c9a8))
* the receipt says what kind of thing was served, and the verdict says when the house did not read it ([#713](https://github.com/getmilpa/app-runtime/issues/713)) ([a0851c1](https://github.com/getmilpa/app-runtime/commit/a0851c1656b0f2205c6c3d129ebc9fb0c44dc86a))
* tolerate broken user plugins for trial repairs and flag dead mutating capabilities ([#858](https://github.com/getmilpa/app-runtime/issues/858)) ([1855b4b](https://github.com/getmilpa/app-runtime/commit/1855b4b1a4c3046404346c03885976b769fa6cbb))
* **trials:** no merge of what actually collides ([#572](https://github.com/getmilpa/app-runtime/issues/572)) ([90275ea](https://github.com/getmilpa/app-runtime/commit/90275ea05644724bab8cc99d5fabac34e9af2306))
* **web:** a reading the house lends ([#601](https://github.com/getmilpa/app-runtime/issues/601)) ([699b730](https://github.com/getmilpa/app-runtime/commit/699b730d7bfaa4f4e1a7761c828e62935d224342))
* what a person decided about a call, the house runs (greenhouse decisions/0600) ([7cd99a6](https://github.com/getmilpa/app-runtime/commit/7cd99a6e66180f6e3f6579fd9396bb53cb678eb5))
* who built a verb may rehearse it — the session that wrote it is handed what its call answered, and its leg goes on (greenhouse decisions/0605) ([#772](https://github.com/getmilpa/app-runtime/issues/772)) ([295f722](https://github.com/getmilpa/app-runtime/commit/295f72207d7e0932339c90b818a5bef5f3cf1fba))
* **witness:** composer boots a staged copy of the house before it lands ([#656](https://github.com/getmilpa/app-runtime/issues/656)) ([3016d21](https://github.com/getmilpa/app-runtime/commit/3016d2121693ee329c151a3121701e302b8a4f2a))


### Bug Fixes

* --deny accepts a tool not offered yet (greenhouse decisions/0553) ([#681](https://github.com/getmilpa/app-runtime/issues/681)) ([890d835](https://github.com/getmilpa/app-runtime/commit/890d8352ee2a7d73bdacd8392af7c00dd304cc7f))
* a child that has ended is answered then — the house no longer waits on a pipe that a process left behind still holds ([#790](https://github.com/getmilpa/app-runtime/issues/790)) ([4288d9c](https://github.com/getmilpa/app-runtime/commit/4288d9c05f6c11f2a84d5f7aeeb73a0044843d6c))
* a client that pipes its messages in and closes its end still gets its answers ([#784](https://github.com/getmilpa/app-runtime/issues/784)) ([9df9db8](https://github.com/getmilpa/app-runtime/commit/9df9db864394ffca1374196bbaec1b2657ae1ecd))
* a confined process boots the live wire with a key of its own (greenhouse evidence/1211) ([#822](https://github.com/getmilpa/app-runtime/issues/822)) ([ea692e6](https://github.com/getmilpa/app-runtime/commit/ea692e6f534a1c21cbf92a98adbbe22a3aaa1212))
* a confined process starts from nothing of its launcher (greenhouse decisions/0629) ([#824](https://github.com/getmilpa/app-runtime/issues/824)) ([35af654](https://github.com/getmilpa/app-runtime/commit/35af6543fd0f2c0988cf271fc833c21157dbfec9))
* a copy of the house never carries what a trial's link points at (greenhouse decisions/0632) ([#827](https://github.com/getmilpa/app-runtime/issues/827)) ([45d7806](https://github.com/getmilpa/app-runtime/commit/45d780699b52efe8e2f7f5d065e74ea390ebcb69))
* a declared house is said as declared, not checked — the doctor is never silent about it, and tells a missing bubblewrap from one that is refused ([#787](https://github.com/getmilpa/app-runtime/issues/787)) ([4deae03](https://github.com/getmilpa/app-runtime/commit/4deae03c93e3741fe6119776b7c85329efbf9ac4))
* a name that is no command is answered with the ones near it ([#785](https://github.com/getmilpa/app-runtime/issues/785)) ([920d5cd](https://github.com/getmilpa/app-runtime/commit/920d5cd2772fbeb9974d2cb72c6815cffe4f30fb))
* a pattern that judges a whole value ends at the end ([#812](https://github.com/getmilpa/app-runtime/issues/812)) ([3e935ab](https://github.com/getmilpa/app-runtime/commit/3e935abc2d668bf504bf2f5626d30fe9f3ee9bfd))
* a process is inside a trial by what its room shows, not by what it is told (greenhouse decisions/0631) ([#828](https://github.com/getmilpa/app-runtime/issues/828)) ([2f88395](https://github.com/getmilpa/app-runtime/commit/2f8839566840e41059a678d7a76ac91a38e9af7e))
* a refusal only a person can lift ends the leg where it happened (greenhouse evidence/1113) ([#710](https://github.com/getmilpa/app-runtime/issues/710)) ([a3ba650](https://github.com/getmilpa/app-runtime/commit/a3ba65066c6be7eb658c3dd0ca7d4fea4201a265))
* a refusal the house knows by reading says the step that is missing ([#735](https://github.com/getmilpa/app-runtime/issues/735)) ([1049dec](https://github.com/getmilpa/app-runtime/commit/1049decd7bd1b0aa286c2ffb6e53e8af4e57cdd5))
* a refused invitation offers no button whoever writes the ceremony's words, and its page says what it is (greenhouse decisions/0617) ([#801](https://github.com/getmilpa/app-runtime/issues/801)) ([b016486](https://github.com/getmilpa/app-runtime/commit/b0164863c7afd0e43f8deccca160000696f2758c))
* a rehearsal is not evidence of the house ([#730](https://github.com/getmilpa/app-runtime/issues/730)) ([18e526c](https://github.com/getmilpa/app-runtime/commit/18e526c8d2b32444360b6f5d02ebd40d9093fb16))
* a repair hint names a call the house runs, and a yes is not spent on one it refuses ([#697](https://github.com/getmilpa/app-runtime/issues/697)) ([8813864](https://github.com/getmilpa/app-runtime/commit/88138646f3b668ec8342e8a909f9417313991189))
* a route served by its scaffold is not the work (greenhouse decisions/0554) ([#683](https://github.com/getmilpa/app-runtime/issues/683)) ([0b78155](https://github.com/getmilpa/app-runtime/commit/0b78155fe1dc6e73d61b4eca503d9ca4a032e3ff))
* a route the goal writes is the only one that closes (greenhouse decisions/0555) ([#685](https://github.com/getmilpa/app-runtime/issues/685)) ([62d75c1](https://github.com/getmilpa/app-runtime/commit/62d75c1b0aec6713bcd0f64d2cd41422ce839abf))
* a scaffold's body is the scaffold's on any route (greenhouse decisions/0556) ([#687](https://github.com/getmilpa/app-runtime/issues/687)) ([a0b3a3a](https://github.com/getmilpa/app-runtime/commit/a0b3a3a5bded5bb9310c73db68abde6d8aae83cc))
* a screen that declares nothing lists nothing, and the house does not close on it (greenhouse evidence/1211) ([#823](https://github.com/getmilpa/app-runtime/issues/823)) ([9fee2a5](https://github.com/getmilpa/app-runtime/commit/9fee2a5393d40af5212e5f9fe5047be5802d526f))
* a screen-served claim sees what the house observed ([#717](https://github.com/getmilpa/app-runtime/issues/717)) ([035d5ea](https://github.com/getmilpa/app-runtime/commit/035d5ea41df61663b9d17f5d2cdf348f6534b7dc))
* a token minted with no scopes holds none — it was read as every scope (greenhouse decisions/0616) ([#800](https://github.com/getmilpa/app-runtime/issues/800)) ([69a3757](https://github.com/getmilpa/app-runtime/commit/69a3757748bba50256366df13f21a56682f696f6))
* a trial and confined work do not read the house's bearer-credential stores ([#802](https://github.com/getmilpa/app-runtime/issues/802)) ([2751232](https://github.com/getmilpa/app-runtime/commit/27512324df84a6cfef6f68d9e87f7cef7971f648))
* a trial does not copy, and a confined call cannot read, the files that hold a secret ([#763](https://github.com/getmilpa/app-runtime/issues/763)) ([d3ece50](https://github.com/getmilpa/app-runtime/commit/d3ece5087177d71364b732ba966dd438a4dc3b9e))
* a trial runs inside an unprivileged container (greenhouse decisions/0558) ([#689](https://github.com/getmilpa/app-runtime/issues/689)) ([2c04974](https://github.com/getmilpa/app-runtime/commit/2c049742c20d67f27ab5a7f691ad5c50a1d00bc6))
* a verb is called on the terminal by the name it declares — an underscore separates only where nothing else does ([#760](https://github.com/getmilpa/app-runtime/issues/760)) ([6e762d3](https://github.com/getmilpa/app-runtime/commit/6e762d395fd81e4b2e328658e33110ff1ad9e143))
* **agent:** a derived closure names the goal's subject, and an unsigned call makes no lasting change as the terminal ([#650](https://github.com/getmilpa/app-runtime/issues/650)) ([f099dfd](https://github.com/getmilpa/app-runtime/commit/f099dfd78b86349b00d4f6325a3c259bea2f544a))
* **agent:** a promotion copies only the bytes a person said yes to (greenhouse decisions/0628) ([#832](https://github.com/getmilpa/app-runtime/issues/832)) ([2e6b8fe](https://github.com/getmilpa/app-runtime/commit/2e6b8fec692282534f26cdca7aa93aa771a4ede9))
* **agent:** a route that fails carries the cause the house logged, in the receipt only ([#666](https://github.com/getmilpa/app-runtime/issues/666)) ([ba6c1db](https://github.com/getmilpa/app-runtime/commit/ba6c1dbe523580a08ae32ecbf450749aded44866))
* **agent:** a scope the panel grants says so and is never a house debt ([#670](https://github.com/getmilpa/app-runtime/issues/670)) ([9c995c4](https://github.com/getmilpa/app-runtime/commit/9c995c4518a9835a54b8c0b5da64f48fa8d90e50))
* **agent:** a seat carries the plugin switch it made in its trial into the house ([#659](https://github.com/getmilpa/app-runtime/issues/659)) ([6f878c1](https://github.com/getmilpa/app-runtime/commit/6f878c17257195194f678bb9221fbd2046e73924))
* **agent:** a short name names its qualified class in the intent contract (greenhouse 0501) ([#622](https://github.com/getmilpa/app-runtime/issues/622)) ([dd6e26b](https://github.com/getmilpa/app-runtime/commit/dd6e26bc93ccc8bcb631f64f564abe298c4afe7e))
* **agent:** a surfaced promotion carries a person’s approval (greenhouse decisions/0634) ([#836](https://github.com/getmilpa/app-runtime/issues/836)) ([86f73f9](https://github.com/getmilpa/app-runtime/commit/86f73f968b2849eac5b8d3cb798cf088923ca192))
* **agent:** a test run is not a change to the house, and the claim door reads the leg's closure ([#652](https://github.com/getmilpa/app-runtime/issues/652)) ([d1511fa](https://github.com/getmilpa/app-runtime/commit/d1511faf8ef9c17d9c7c8c9f97a50e431ecbe31a))
* **agent:** a writer the house boots a copy for still boots it inside a leg's trial ([#657](https://github.com/getmilpa/app-runtime/issues/657)) ([59346ff](https://github.com/getmilpa/app-runtime/commit/59346ff8527b1937b2e774f982db4b039982ff41))
* **agent:** advertise pending multipart promotion exactly ([d44d25c](https://github.com/getmilpa/app-runtime/commit/d44d25ccbcd2ea75d706366eec5a18b164bff3eb))
* **agent:** advertise pending multipart promotion exactly ([ca5b01d](https://github.com/getmilpa/app-runtime/commit/ca5b01d9a3d3d53bc1b9102ccac31be2797510a2))
* **agent:** an undeclared model is the one the endpoint serves, and the banner stops naming a fallback ([#667](https://github.com/getmilpa/app-runtime/issues/667)) ([66a55ba](https://github.com/getmilpa/app-runtime/commit/66a55ba4cc0a95a5439c0d4256c017040c3ef3ca))
* **agent:** derive the output limit from the window; ask in English ([#637](https://github.com/getmilpa/app-runtime/issues/637)) ([1b6b2c6](https://github.com/getmilpa/app-runtime/commit/1b6b2c6e2dc8cba2b7a6a6eecc4cdcae0296972e))
* **agent:** finishing is a way out ([#591](https://github.com/getmilpa/app-runtime/issues/591)) ([1e6dd99](https://github.com/getmilpa/app-runtime/commit/1e6dd993ff4692abc46704a9dfcce1819eb0b0a1))
* **agent:** guard planned make writes and cap the base prompt ([#954](https://github.com/getmilpa/app-runtime/issues/954)) ([5aa80bc](https://github.com/getmilpa/app-runtime/commit/5aa80bc4871f32c1eb8aa6621688dbdbd2862297))
* **agent:** isolate ordinary session tool projections ([a84cc4e](https://github.com/getmilpa/app-runtime/commit/a84cc4eb576190320dae9ba2159759f6949ffb0a))
* **agent:** isolate ordinary session tool projections ([f858eb7](https://github.com/getmilpa/app-runtime/commit/f858eb7e9114445ec955d1d42430b103a6b451f6))
* **agent:** keep final answer incomplete while first tool is pending ([#530](https://github.com/getmilpa/app-runtime/issues/530)) ([18f000b](https://github.com/getmilpa/app-runtime/commit/18f000be7f63d88ecddbb75cdd85529e3e36f218))
* **agent:** point rejected proposals to recorded edit ([bcfdf20](https://github.com/getmilpa/app-runtime/commit/bcfdf20307b0282e9ad8172b87e15dd835b68142))
* **agent:** point rejected proposals to recorded edit ([ff36b47](https://github.com/getmilpa/app-runtime/commit/ff36b472c4df7e3d9b5dc816ba0209a108cdd928))
* **agent:** preserve trusted PHP extensions in confined processes ([#913](https://github.com/getmilpa/app-runtime/issues/913)) ([a5764b6](https://github.com/getmilpa/app-runtime/commit/a5764b678121129328e36972ac8e503cad954a23))
* **agent:** project native references for recorded tool results ([0dde2cd](https://github.com/getmilpa/app-runtime/commit/0dde2cd0b8081ab12b1ae450f8615a9879844166))
* **agent:** project native references for recorded tool results ([9afd20f](https://github.com/getmilpa/app-runtime/commit/9afd20f0e00d8112a9f12eceb34af608450bd433))
* **agent:** re-observe booted plugins on milpa.lock and sharpen refused_all guidance ([#862](https://github.com/getmilpa/app-runtime/issues/862)) ([274bf02](https://github.com/getmilpa/app-runtime/commit/274bf02fbc8675054d6694102d4f146b3a926d57))
* **agent:** remember interruptions, observe the house, name the verb ([#570](https://github.com/getmilpa/app-runtime/issues/570)) ([cb0482c](https://github.com/getmilpa/app-runtime/commit/cb0482c9038df45213f9ef800cd59b380353914f))
* **agent:** resume pending multipart promotion ([d0d2fbb](https://github.com/getmilpa/app-runtime/commit/d0d2fbbcd003485428cbf8fc8e157987fbe4a3ab))
* **agent:** resume pending multipart promotion ([00174f0](https://github.com/getmilpa/app-runtime/commit/00174f060ffa30e1377c2d27737f797bbf731141))
* **agent:** retain fresh pending promotion ([cf924df](https://github.com/getmilpa/app-runtime/commit/cf924df007634b07d1a6619769218d99e852fd33))
* **agent:** retain fresh pending promotion ([61e09eb](https://github.com/getmilpa/app-runtime/commit/61e09eba2f8bf35f2cfe80b41f7c3756f1019e50))
* **agent:** surface bounded trial failure summaries ([563277b](https://github.com/getmilpa/app-runtime/commit/563277b996f090b5017d36f2999ff1f73fb8cb82))
* **agent:** surface bounded trial failure summaries ([eb606c6](https://github.com/getmilpa/app-runtime/commit/eb606c604562ef2f85d48922a5e324a43e2bcb2e))
* **agent:** the house asks the question the model put in prose ([#586](https://github.com/getmilpa/app-runtime/issues/586)) ([add7635](https://github.com/getmilpa/app-runtime/commit/add76356d29d8dc48c5751382238fa5e8acd0050))
* **agent:** the house's voice is not an answer ([#588](https://github.com/getmilpa/app-runtime/issues/588)) ([5f3b1d3](https://github.com/getmilpa/app-runtime/commit/5f3b1d33c6956d77e1d04edc845c1a0abad3f493))
* **agent:** the line check reads the session's opening, and the epilogue reads the final verdict ([#643](https://github.com/getmilpa/app-runtime/issues/643)) ([b085a94](https://github.com/getmilpa/app-runtime/commit/b085a94e9fce754bb920a66d72f97738f9d1db6c))
* **agent:** the refusal teaches the reference ([#605](https://github.com/getmilpa/app-runtime/issues/605)) ([869e7b8](https://github.com/getmilpa/app-runtime/commit/869e7b8f6021da5fbe33fb8c546774878209aaf2))
* **agent:** trigger refused_all only when no mutating pass answered ([#860](https://github.com/getmilpa/app-runtime/issues/860)) ([c17946a](https://github.com/getmilpa/app-runtime/commit/c17946a7c9d93a9b91fb41fb2decd8785f496f69))
* align skill instructions with the governed tool offer ([bad7dc5](https://github.com/getmilpa/app-runtime/commit/bad7dc50c0b0457462834e0773a2f014a26dc877))
* align skill instructions with the governed tool offer ([9687181](https://github.com/getmilpa/app-runtime/commit/96871811992fcb3d0dda2cbeedbc8c7ffb79828a))
* an example in what a session reads shows the form of the value, never a name ([#749](https://github.com/getmilpa/app-runtime/issues/749)) ([9196811](https://github.com/getmilpa/app-runtime/commit/919681142dfcffba2817498c39bda2af13e14a6b))
* an invitation that admits nobody offers no button, and says why where it would be ([#798](https://github.com/getmilpa/app-runtime/issues/798)) ([e1bfecc](https://github.com/getmilpa/app-runtime/commit/e1bfecc66d17b75e0d9c8ed913e3654f47416a2f))
* **app-runtime:** derive trial recovery from the staging guard ([#951](https://github.com/getmilpa/app-runtime/issues/951)) ([7b8e5d8](https://github.com/getmilpa/app-runtime/commit/7b8e5d8c86b3afece9b273bd995dccca2bfc2dea))
* **app-runtime:** detect only active capability declarations ([#948](https://github.com/getmilpa/app-runtime/issues/948)) ([06832a5](https://github.com/getmilpa/app-runtime/commit/06832a57df575dfe22ad61fd3a36fe30f27e5bfc))
* **app-runtime:** distinguish installed capabilities from wired capabilities ([#945](https://github.com/getmilpa/app-runtime/issues/945)) ([a5fba2e](https://github.com/getmilpa/app-runtime/commit/a5fba2e718d3a509f5773aa14c45cd8f954a15ac))
* **app-runtime:** exclude private admin wire state from candidates and trials ([#935](https://github.com/getmilpa/app-runtime/issues/935)) ([470ae05](https://github.com/getmilpa/app-runtime/commit/470ae05083d15605129b2b7c2d3358b7505f82d4))
* **app-runtime:** ignore trial caches and keep closure and consent scoped to the request ([#915](https://github.com/getmilpa/app-runtime/issues/915)) ([08ccd36](https://github.com/getmilpa/app-runtime/commit/08ccd3615a01417f5527b720b7bf417862778332))
* **app-runtime:** refuse invalid secret overlays before replacing credentials ([#932](https://github.com/getmilpa/app-runtime/issues/932)) ([6f1c76a](https://github.com/getmilpa/app-runtime/commit/6f1c76acf5dd4aff7593020a76e540426689c138))
* **app-runtime:** resolve repair commands before plugin boot ([#942](https://github.com/getmilpa/app-runtime/issues/942)) ([7341ed7](https://github.com/getmilpa/app-runtime/commit/7341ed7ad1fd74809edd1b1d9c6e9cdfef4a3c99))
* **authoring:** the boundary judges the permission of the operation that runs ([#672](https://github.com/getmilpa/app-runtime/issues/672)) ([2378eda](https://github.com/getmilpa/app-runtime/commit/2378edaea312b596139bf016fb7a2e9bc77c9ed9))
* **auth:** require agent:read scope on agent:observe and session:owner ([2ca329d](https://github.com/getmilpa/app-runtime/commit/2ca329d2d11f6a3ab3523dc3a3816e277e3b1bc7))
* **auth:** require agent:read scope on agent:observe and session:owner ([e7f56d7](https://github.com/getmilpa/app-runtime/commit/e7f56d7fdc01abd2e7427c575d770f1973f6fd17))
* bind assembly retries to observed file inputs ([#528](https://github.com/getmilpa/app-runtime/issues/528)) ([cfd8579](https://github.com/getmilpa/app-runtime/commit/cfd8579693813b23356ad9742b0c9fe3a4252bca))
* **capabilities:** enable declares installed identity's relying party and wires what it requires ([#640](https://github.com/getmilpa/app-runtime/issues/640)) ([ee0bd14](https://github.com/getmilpa/app-runtime/commit/ee0bd14630880765beee9ce42af3f7fbdb80f57c))
* **capabilities:** enabling what is installed declares what it lacks ([#557](https://github.com/getmilpa/app-runtime/issues/557)) ([c306a42](https://github.com/getmilpa/app-runtime/commit/c306a4293dc07da362837a4e71cea7cc65312614))
* clarify case-sensitive plugin permission mismatches ([#526](https://github.com/getmilpa/app-runtime/issues/526)) ([2bcfc17](https://github.com/getmilpa/app-runtime/commit/2bcfc1797bd3eaf518b8fc1e4ff470667bfa3edf))
* clarify promotion before continuing a trial part ([d0f71cd](https://github.com/getmilpa/app-runtime/commit/d0f71cdbc854d91f11c712961e4b27c870654a3f))
* clarify promotion before continuing a trial part ([f6b5a0b](https://github.com/getmilpa/app-runtime/commit/f6b5a0b1e1ee2684279afe2afe9edf6335a2e7e6))
* code nobody applied yet runs confined at every door (greenhouse decisions/0626) ([#820](https://github.com/getmilpa/app-runtime/issues/820)) ([03a3ac0](https://github.com/getmilpa/app-runtime/commit/03a3ac0b158e19a85032911977234759abd191fa))
* **components:** a word binds where its root can ([#576](https://github.com/getmilpa/app-runtime/issues/576)) ([a5545f7](https://github.com/getmilpa/app-runtime/commit/a5545f7ee4c89be37bc3cfe15da205c1fe927fde))
* **components:** a word does not promise what its root cannot receive ([#580](https://github.com/getmilpa/app-runtime/issues/580)) ([c8896b0](https://github.com/getmilpa/app-runtime/commit/c8896b037ad3fe150b41a8a174c694e11cf4bfa9))
* **config:** config:set declares its value as any JSON value by name ([#648](https://github.com/getmilpa/app-runtime/issues/648)) ([779aec9](https://github.com/getmilpa/app-runtime/commit/779aec9a78359b30bf61431b51ab0bb5f3332189))
* **config:** keep UTF-8 character boundaries in StreamingSecretRedaction and isolate live progress broadcast failures ([43dbbf7](https://github.com/getmilpa/app-runtime/commit/43dbbf7aa69c71f74103e3b2ab3c459b7429e26a))
* **config:** keep UTF-8 character boundaries in StreamingSecretRedaction and isolate live progress broadcast failures ([565f1aa](https://github.com/getmilpa/app-runtime/commit/565f1aa0b0667a5e1afce57de71d69633ecb49bc))
* **console:** coa chat, coa shell and coa mcp sign for nobody either ([#655](https://github.com/getmilpa/app-runtime/issues/655)) ([d977663](https://github.com/getmilpa/app-runtime/commit/d977663699135b927199594a7a02940d86774da5))
* **console:** the terminal comes back after every child, and Ctrl-C leaves a turn ([#647](https://github.com/getmilpa/app-runtime/issues/647)) ([2aed157](https://github.com/getmilpa/app-runtime/commit/2aed157049e9666ea4febe50025fd28c096988d1))
* **dx:** asking what a recipe would do no longer costs a signature ([#551](https://github.com/getmilpa/app-runtime/issues/551)) ([35e3f78](https://github.com/getmilpa/app-runtime/commit/35e3f784a428d68532263e08aba9ab87d1fe6c9b))
* emit JSON error document on boot failures when --json is passed ([#901](https://github.com/getmilpa/app-runtime/issues/901)) ([59b8c82](https://github.com/getmilpa/app-runtime/commit/59b8c82ec5dd2fb091bd5988e52b137a246c81a5))
* enabling a capability takes a person's acceptance of an unconfined boot, on the console (greenhouse decisions/0630) ([#825](https://github.com/getmilpa/app-runtime/issues/825)) ([b728d41](https://github.com/getmilpa/app-runtime/commit/b728d419a6ca626f4e62171145f07fcec0d9ad76))
* enforce atomic foundation writes, unified pre-dispatch validation, child denial inheritance, and Anthropic intake parity ([#909](https://github.com/getmilpa/app-runtime/issues/909)) ([92b94cf](https://github.com/getmilpa/app-runtime/commit/92b94cf898aafb926461929296068f74dcc6a991))
* **entities:** one entity name, every door ([#584](https://github.com/getmilpa/app-runtime/issues/584)) ([71cf28a](https://github.com/getmilpa/app-runtime/commit/71cf28a42e41e7a98cbf393ee9346b71bdd37741))
* expose native invocation state to resumed agents ([e6e0d09](https://github.com/getmilpa/app-runtime/commit/e6e0d09129e990b710880ed5980f2f386086995f))
* expose native invocation state to resumed agents ([a7974dd](https://github.com/getmilpa/app-runtime/commit/a7974dd6a3eb6946fb8e8b7fd55dd77b579f100e))
* founding refuses a domain or an objective that says nothing (greenhouse decisions/0566) ([#694](https://github.com/getmilpa/app-runtime/issues/694)) ([c015a12](https://github.com/getmilpa/app-runtime/commit/c015a12928fa3548d575503924d46861a94adf70))
* **framework:** what is taken stays written ([#599](https://github.com/getmilpa/app-runtime/issues/599)) ([881bfbc](https://github.com/getmilpa/app-runtime/commit/881bfbcbd205fe9a77f78f0f6782d96b26cf0800))
* **frontier:** a grant says what it opens, and write over existing work is never one touch ([#630](https://github.com/getmilpa/app-runtime/issues/630)) ([112483e](https://github.com/getmilpa/app-runtime/commit/112483e76165fddbba971a212626b74dedd93efa))
* **frontier:** offer a grant only for a real or a named plugin ([#618](https://github.com/getmilpa/app-runtime/issues/618)) ([46501a1](https://github.com/getmilpa/app-runtime/commit/46501a1b9314611d67f009c6aab03b2e9582b743))
* harden outbound mutation consent, pause redaction, admission cards, and UI scope predicates ([#895](https://github.com/getmilpa/app-runtime/issues/895)) ([663da95](https://github.com/getmilpa/app-runtime/commit/663da955df5c92aaa107e7f5aecbd94943ae62ba))
* house:context says the storage the house runs on, not the block its config spells ([#706](https://github.com/getmilpa/app-runtime/issues/706)) ([e434d02](https://github.com/getmilpa/app-runtime/commit/e434d02e8454f618263ddf78c038bd79f4d2b115))
* **identity:** a name holds one seat — identity:seat and identity:accept refuse a second one ([#665](https://github.com/getmilpa/app-runtime/issues/665)) ([1f84714](https://github.com/getmilpa/app-runtime/commit/1f84714062668985b5fc5b45f2ed5eea4735ebdd))
* infer unique granted plugin for filtered tests and unify Anthropic model resolution ([#868](https://github.com/getmilpa/app-runtime/issues/868)) ([272f868](https://github.com/getmilpa/app-runtime/commit/272f8680013ff6ac47585bd570f8129235b32006))
* keep live presentation stable across actions ([a72e88e](https://github.com/getmilpa/app-runtime/commit/a72e88e30e02988bdc3d17dbb0a3d3fdd370c993))
* keep multipart trials open and verify staging before promotion ([#923](https://github.com/getmilpa/app-runtime/issues/923)) ([ecaba94](https://github.com/getmilpa/app-runtime/commit/ecaba940e55ca2142d593a67ce9bd34306b171e2))
* **live:** an app without milpa/auth has an anonymous caller, not a 500 ([#555](https://github.com/getmilpa/app-runtime/issues/555)) ([4e03306](https://github.com/getmilpa/app-runtime/commit/4e03306b4267ca4912b5437d648366003d395952))
* no comment or fixture carries a user name, a private address or a lab key (greenhouse evidence/1192) ([#796](https://github.com/getmilpa/app-runtime/issues/796)) ([8f65b3f](https://github.com/getmilpa/app-runtime/commit/8f65b3f8590914737c515bc11609aa450f636fb9))
* no comment or fixture names a lab machine (greenhouse evidence/1144) ([#794](https://github.com/getmilpa/app-runtime/issues/794)) ([cd85806](https://github.com/getmilpa/app-runtime/commit/cd858062c6a7c16a2d68d14f40defa208e5776f0))
* no copy of the house carries its books of who may do what (greenhouse decisions/0625) ([#818](https://github.com/getmilpa/app-runtime/issues/818)) ([73ba1c9](https://github.com/getmilpa/app-runtime/commit/73ba1c92f2070f84d9c0226b28c6585694e85b2a))
* **passkey:** a house from 0.200.x keeps booting on 0.201, held to the origins a new house gets written ([#662](https://github.com/getmilpa/app-runtime/issues/662)) ([6b96e5a](https://github.com/getmilpa/app-runtime/commit/6b96e5a6f12da5a5e8ab54ad7b5ce4d9c32caa85))
* preserve access to own recorded arguments during recovery ([85e375c](https://github.com/getmilpa/app-runtime/commit/85e375c0eab8c46a45f87a50b92d8a727f362f94))
* preserve no-dev installs, atomic dev-lock handling, and per-request word scopes ([#907](https://github.com/getmilpa/app-runtime/issues/907)) ([8d4a77a](https://github.com/getmilpa/app-runtime/commit/8d4a77aee339b8b5d740c13efc24e093160d39e5))
* preserve own recorded arguments during progress recovery ([203f0ee](https://github.com/getmilpa/app-runtime/commit/203f0ee9c02bddbc2efee585b9b59c8b7d06e3c5))
* promote plugin configuration, and keep runtime outcomes out of the model's voice ([#560](https://github.com/getmilpa/app-runtime/issues/560)) ([9ab43f1](https://github.com/getmilpa/app-runtime/commit/9ab43f1c32fcd81cfc0c816532052dbf5baf03b8))
* quote shell arguments byte for byte, whatever the locale ([#810](https://github.com/getmilpa/app-runtime/issues/810)) ([b299a66](https://github.com/getmilpa/app-runtime/commit/b299a669be6b1b29d3c4a4b97dac48c3a5a7cb9b))
* **recipe:** a finished recipe says what its steps left for a human ([#553](https://github.com/getmilpa/app-runtime/issues/553)) ([3ce99ec](https://github.com/getmilpa/app-runtime/commit/3ce99ec9e059b61dfeeb69cca87cfe095362233c))
* refresh skill instructions within an invocation (Greenhouse 0867) ([9ffb384](https://github.com/getmilpa/app-runtime/commit/9ffb3842c9523d4ba67bb20d1c075f24d377ea90))
* **resident:** seat Dynamic UI v2 scopes and allow resident proposal:raise ([#893](https://github.com/getmilpa/app-runtime/issues/893)) ([559455d](https://github.com/getmilpa/app-runtime/commit/559455d82c81d2a6b50fa5dfe3f2f4f3f52764e3))
* retain optional gateway detection across analysis vendors ([ce0d9cd](https://github.com/getmilpa/app-runtime/commit/ce0d9cd21811caa09a9c0c980bacb5869ef749bd))
* retain optional gateway detection across analysis vendors ([b6bd45b](https://github.com/getmilpa/app-runtime/commit/b6bd45bb8d55456f9af583cc2632eda977fa685c))
* retain own recorded-result access during recovery ([1b166f8](https://github.com/getmilpa/app-runtime/commit/1b166f86b15ad401ba700bae7165801f425e7272))
* retain own recorded-result access during recovery ([4cf629f](https://github.com/getmilpa/app-runtime/commit/4cf629fa02e36bae0b6e7bf08719feffc20f3196))
* return recovery-hidden read refusals within existing limits ([8b90716](https://github.com/getmilpa/app-runtime/commit/8b90716c329400a6b46f6f66d1371b64039ca82d))
* return recovery-hidden read refusals within existing limits ([4c87120](https://github.com/getmilpa/app-runtime/commit/4c8712041f73627403fba49346dc7e481491f437))
* scope rehearsal consent to a single confined trial ([#911](https://github.com/getmilpa/app-runtime/issues/911)) ([f7af2f1](https://github.com/getmilpa/app-runtime/commit/f7af2f1aa1365b29875407a0cdbd36c56cb9f9be))
* screen:observe asks the house in a process of its own, not the process that asks ([#705](https://github.com/getmilpa/app-runtime/issues/705)) ([e570140](https://github.com/getmilpa/app-runtime/commit/e570140ec8eb306f98e21e8e83e68e870d1a0621))
* **screens:** a served receipt is earned, and an unmounted wire names its fix ([#558](https://github.com/getmilpa/app-runtime/issues/558)) ([8af711c](https://github.com/getmilpa/app-runtime/commit/8af711c71c529132162e3044d150f15b4a3f6914))
* **screens:** an entity is named without backslashes ([#582](https://github.com/getmilpa/app-runtime/issues/582)) ([a0c5e45](https://github.com/getmilpa/app-runtime/commit/a0c5e4539798594c6328aec370e8e3f8ea1ba1b9))
* **screens:** children obey the contract their root obeys ([#597](https://github.com/getmilpa/app-runtime/issues/597)) ([8fd5479](https://github.com/getmilpa/app-runtime/commit/8fd547919c49d19e7ac23aafad5e3e8c24009c2d))
* share the session ledger reader across agent and promotion operations ([#917](https://github.com/getmilpa/app-runtime/issues/917)) ([3a69127](https://github.com/getmilpa/app-runtime/commit/3a69127dee27cda38707f16c017a794dfed8400c))
* stop recorded result reader recursion ([43679e5](https://github.com/getmilpa/app-runtime/commit/43679e5cc6a4ce8bbc2ace6f12d171397b7dc588))
* support recorded proposal repair inside composable trial workspaces ([#866](https://github.com/getmilpa/app-runtime/issues/866)) ([73aaa56](https://github.com/getmilpa/app-runtime/commit/73aaa5683d1b77b007314bbe0b84ea52f84a85aa))
* sync composer.lock content-hash after widening first-party pins ([#905](https://github.com/getmilpa/app-runtime/issues/905)) ([9baab00](https://github.com/getmilpa/app-runtime/commit/9baab009336ef67803c8520ea013845abdb91a06))
* the admission card says how this house runs a call, not how a house with confinement on would ([#747](https://github.com/getmilpa/app-runtime/issues/747)) ([9fd59e3](https://github.com/getmilpa/app-runtime/commit/9fd59e3961a944d94f85b3022957e9ad711cda1a))
* the closure waits on a call whose admission is suspended, and a grant lifts every pending refusal of the call it was given for (greenhouse decisions/0599) ([#782](https://github.com/getmilpa/app-runtime/issues/782)) ([a74be80](https://github.com/getmilpa/app-runtime/commit/a74be8023756689a052a6daf281175db7888f0a7))
* the consent wire answers yes/no; a recorded or posted sí still reads as yes ([#644](https://github.com/getmilpa/app-runtime/issues/644)) ([384581b](https://github.com/getmilpa/app-runtime/commit/384581ba0503fd0abfa640aff2128ac8c788b2ef))
* the contract of work:claim-verified says which reference the session holds (greenhouse evidence/1116) ([#715](https://github.com/getmilpa/app-runtime/issues/715)) ([becbbaf](https://github.com/getmilpa/app-runtime/commit/becbbafb7dc4ee886d2018834f48baac1d532ede))
* the contracts of plan, todo and token:revoke are in English ([#751](https://github.com/getmilpa/app-runtime/issues/751)) ([235e12b](https://github.com/getmilpa/app-runtime/commit/235e12b0864d3a6c9601de97a15744fbf4a025f0))
* the hint beside a refusal says where the cure is, when it is not in the file ([#758](https://github.com/getmilpa/app-runtime/issues/758)) ([4430bd9](https://github.com/getmilpa/app-runtime/commit/4430bd9c75d3efd4f712fced5e96931656eef724))
* the house asks for the agent runtime that records where work ran, and the panel that admits and withdraws ([#748](https://github.com/getmilpa/app-runtime/issues/748)) ([1de2107](https://github.com/getmilpa/app-runtime/commit/1de21077d13a4a0aa36653d045e80936e9b12771))
* the house asks for the panel that says what admitting closes and what a grant suspends ([#757](https://github.com/getmilpa/app-runtime/issues/757)) ([d3e1457](https://github.com/getmilpa/app-runtime/commit/d3e145798aa6223bd3d6d9749c190f1e56668b56))
* the house closes only over a page that lists ([#704](https://github.com/getmilpa/app-runtime/issues/704)) ([13903c4](https://github.com/getmilpa/app-runtime/commit/13903c419e1aafd30d75eb7789a91c62206c3301))
* the house does not close on what it last saw throw — at the end of the leg it runs it again, and until then no record closes over it (greenhouse decisions/0605) ([#774](https://github.com/getmilpa/app-runtime/issues/774)) ([eac4339](https://github.com/getmilpa/app-runtime/commit/eac43391ad991ec08592417eae8635cf24350666))
* the house's closure verdict reaches the surface watching the session (greenhouse decisions/0563) ([#692](https://github.com/getmilpa/app-runtime/issues/692)) ([d40ef63](https://github.com/getmilpa/app-runtime/commit/d40ef635610940254ab0409ef8e7aa5483cb6d9d))
* the house's secrets do not travel to the model ([#699](https://github.com/getmilpa/app-runtime/issues/699)) ([83d94a2](https://github.com/getmilpa/app-runtime/commit/83d94a2833f7cc57fe8ed32b7052174e19783045))
* the in-trial boot check does not nest a confinement (0.219.0 regression) ([#783](https://github.com/getmilpa/app-runtime/issues/783)) ([aa99503](https://github.com/getmilpa/app-runtime/commit/aa99503101ef29a4dc0571f9472c59ad09029cff))
* the key of a declared endpoint is a secret the house keeps ([#733](https://github.com/getmilpa/app-runtime/issues/733)) ([53579eb](https://github.com/getmilpa/app-runtime/commit/53579eb04d69fef4e13fb04eb2891ec65523af90))
* the locators of recorded results ride after the conversation, and the system prompt stays the same ([#711](https://github.com/getmilpa/app-runtime/issues/711)) ([f2e6599](https://github.com/getmilpa/app-runtime/commit/f2e6599637b61fa2b0ef20c80ed11fc0b704515d))
* the low findings of the anchors review ([#813](https://github.com/getmilpa/app-runtime/issues/813)) ([b1c0795](https://github.com/getmilpa/app-runtime/commit/b1c0795d19099bebb68431383b8a15aeaeccfe9c))
* the package ships no session log of its own ([#742](https://github.com/getmilpa/app-runtime/issues/742)) ([87b93f9](https://github.com/getmilpa/app-runtime/commit/87b93f9761b325bfc0302eae420e9ecb6754824a))
* the runtime admits no milpa/console older than the one its host signer is written against (greenhouse evidence/1191) ([#792](https://github.com/getmilpa/app-runtime/issues/792)) ([ce4fd00](https://github.com/getmilpa/app-runtime/commit/ce4fd00ca8ec786ce2b604bf37b1c5b6bdae9604))
* tool names meet the catalogue by identity, and auto asks for what no grant can admit (greenhouse decisions/0550) ([#679](https://github.com/getmilpa/app-runtime/issues/679)) ([443fe46](https://github.com/getmilpa/app-runtime/commit/443fe46973674eeeacabe4cb643844d5698b7d80))
* **trial:** a promotion that breaks a route of the house does not land ([#669](https://github.com/getmilpa/app-runtime/issues/669)) ([d5ce11f](https://github.com/getmilpa/app-runtime/commit/d5ce11fd3c73883b18a686224b4e8ee7e11d754b))
* **trial:** confine the escape surface — environment, host sockets, /proc, IPC, session, and the shell's authority ([#807](https://github.com/getmilpa/app-runtime/issues/807)) ([cb6e728](https://github.com/getmilpa/app-runtime/commit/cb6e728cf7cc09542499acab0bd22228231063e5))
* **trial:** record trial_promoted in the consenting session, one writer per door (greenhouse decisions/0640) ([bea5b25](https://github.com/getmilpa/app-runtime/commit/bea5b255d307abbb3bf829f1e84e0ce5361d49cf))
* **trial:** record trial_promoted in the consenting session, one writer per door (greenhouse decisions/0640) ([ed3f495](https://github.com/getmilpa/app-runtime/commit/ed3f495fc039c3fdbef0954e315e36c3ac4802f5))
* **trial:** refuse promoting unfinished .milpa-part staging files ([#882](https://github.com/getmilpa/app-runtime/issues/882)) ([9316b31](https://github.com/getmilpa/app-runtime/commit/9316b311694c2fdcb82a10bceef8a1b9ea3a3c3a))
* **trials:** a refusal in a trial reaches the agent with its reason ([#574](https://github.com/getmilpa/app-runtime/issues/574)) ([0949711](https://github.com/getmilpa/app-runtime/commit/0949711553d57a92e7ae360ca5cc7e10a78e7c37))
* **trial:** skip withdrawn promotion questions, clarify no, and record trial_discarded (greenhouse decisions/0641) ([2110eca](https://github.com/getmilpa/app-runtime/commit/2110eca4f59f87b4685e8af1f0131256698b4c66))
* **trial:** skip withdrawn promotion questions, clarify no, and record trial_discarded (greenhouse decisions/0641) ([ac865ff](https://github.com/getmilpa/app-runtime/commit/ac865ff436dfe1410d3cd78acb4543c5adc3c283))
* two comparisons PHPStan 2.3 proves constant in the agent run ([#707](https://github.com/getmilpa/app-runtime/issues/707)) ([5e0b99a](https://github.com/getmilpa/app-runtime/commit/5e0b99a0272cce92a56493d83a08f8d9df767581))
* verify signed capability catalogues and preserve valid snapshots ([#919](https://github.com/getmilpa/app-runtime/issues/919)) ([a3e7cff](https://github.com/getmilpa/app-runtime/commit/a3e7cffa6447d8ffff296f37e91bc8e2d2610c04))
* verify staging cleanup against trial history and candidate bytes ([#921](https://github.com/getmilpa/app-runtime/issues/921)) ([a255d20](https://github.com/getmilpa/app-runtime/commit/a255d20b19e81f362a87e4c9795c70732ee83edb))
* **web:** a lent reading says its audience ([#603](https://github.com/getmilpa/app-runtime/issues/603)) ([3217d37](https://github.com/getmilpa/app-runtime/commit/3217d37189f59c78063d39cb62903cbac6722648))
* what Composer stages boots confined, and only a person accepts an unconfined boot (greenhouse decisions/0627) ([#821](https://github.com/getmilpa/app-runtime/issues/821)) ([9bb0a86](https://github.com/getmilpa/app-runtime/commit/9bb0a86d8ec9c0327aa94b799341d3190f60d6c2))
* what the house ran and threw is said to the session that wrote it — and kept as any tool's result is (greenhouse decisions/0605) ([#770](https://github.com/getmilpa/app-runtime/issues/770)) ([30a3250](https://github.com/getmilpa/app-runtime/commit/30a325065c5f2904278a85730bdaec7d9b10eeba))
* withhold ephemeral authorizations from trial copies and exempt trial-born edits ([#856](https://github.com/getmilpa/app-runtime/issues/856)) ([a6a46f6](https://github.com/getmilpa/app-runtime/commit/a6a46f61d671599647bc00cc0733134f2f7c2f57))


### Performance Improvements

* **agent:** a leg reads its session once and runs with the memory the house declares ([#635](https://github.com/getmilpa/app-runtime/issues/635)) ([0431284](https://github.com/getmilpa/app-runtime/commit/0431284235d442b7dc6ca209030f43d074b3405d))


### Miscellaneous Chores

* re-cut 0.221.2 ([#805](https://github.com/getmilpa/app-runtime/issues/805)) ([ef9e197](https://github.com/getmilpa/app-runtime/commit/ef9e197b78e306195de16594a6326e396539b975))

## [0.248.0](https://github.com/getmilpa/app-runtime/compare/v0.247.0...v0.248.0) (2026-12-22)


### Features

* **runtime:** share boot config and declare served passkey origins ([#963](https://github.com/getmilpa/app-runtime/issues/963)) ([87ab78f](https://github.com/getmilpa/app-runtime/commit/87ab78f3ec274b423491c639a4c8cdda7c514ec8))

## [0.247.0](https://github.com/getmilpa/app-runtime/compare/v0.246.0...v0.247.0) (2026-12-21)


### Features

* **capabilities:** list four more offline opt-ins ([#960](https://github.com/getmilpa/app-runtime/issues/960)) ([63e42dd](https://github.com/getmilpa/app-runtime/commit/63e42dd4eda052068ebf329b2fe73b4a54d76a4d))

## [0.246.0](https://github.com/getmilpa/app-runtime/compare/v0.245.5...v0.246.0) (2026-12-21)


### Features

* **routes:** expose host scopes and count unobserved targets ([#957](https://github.com/getmilpa/app-runtime/issues/957)) ([f7ae64c](https://github.com/getmilpa/app-runtime/commit/f7ae64c0884886756866aa0251a28d1a3d42bf5b))

## [0.245.5](https://github.com/getmilpa/app-runtime/compare/v0.245.4...v0.245.5) (2026-12-21)


### Bug Fixes

* **agent:** guard planned make writes and cap the base prompt ([#954](https://github.com/getmilpa/app-runtime/issues/954)) ([5aa80bc](https://github.com/getmilpa/app-runtime/commit/5aa80bc4871f32c1eb8aa6621688dbdbd2862297))

## [0.245.4](https://github.com/getmilpa/app-runtime/compare/v0.245.3...v0.245.4) (2026-12-21)


### Bug Fixes

* **app-runtime:** derive trial recovery from the staging guard ([#951](https://github.com/getmilpa/app-runtime/issues/951)) ([7b8e5d8](https://github.com/getmilpa/app-runtime/commit/7b8e5d8c86b3afece9b273bd995dccca2bfc2dea))

## [0.245.3](https://github.com/getmilpa/app-runtime/compare/v0.245.2...v0.245.3) (2026-12-21)


### Bug Fixes

* **app-runtime:** detect only active capability declarations ([#948](https://github.com/getmilpa/app-runtime/issues/948)) ([06832a5](https://github.com/getmilpa/app-runtime/commit/06832a57df575dfe22ad61fd3a36fe30f27e5bfc))

## [0.245.2](https://github.com/getmilpa/app-runtime/compare/v0.245.1...v0.245.2) (2026-12-20)


### Bug Fixes

* **app-runtime:** distinguish installed capabilities from wired capabilities ([#945](https://github.com/getmilpa/app-runtime/issues/945)) ([a5fba2e](https://github.com/getmilpa/app-runtime/commit/a5fba2e718d3a509f5773aa14c45cd8f954a15ac))

## [0.245.1](https://github.com/getmilpa/app-runtime/compare/v0.245.0...v0.245.1) (2026-12-20)


### Bug Fixes

* **app-runtime:** resolve repair commands before plugin boot ([#942](https://github.com/getmilpa/app-runtime/issues/942)) ([7341ed7](https://github.com/getmilpa/app-runtime/commit/7341ed7ad1fd74809edd1b1d9c6e9cdfef4a3c99))

## [0.245.0](https://github.com/getmilpa/app-runtime/compare/v0.244.2...v0.245.0) (2026-12-20)


### Features

* **app-runtime:** wire lazy capability defaults and preserve session write semantics ([#939](https://github.com/getmilpa/app-runtime/issues/939)) ([87d8d30](https://github.com/getmilpa/app-runtime/commit/87d8d308d87b627684d32eb6fc05c162308bf4df))

## [0.244.2](https://github.com/getmilpa/app-runtime/compare/v0.244.1...v0.244.2) (2026-12-20)


### Bug Fixes

* **app-runtime:** exclude private admin wire state from candidates and trials ([#935](https://github.com/getmilpa/app-runtime/issues/935)) ([470ae05](https://github.com/getmilpa/app-runtime/commit/470ae05083d15605129b2b7c2d3358b7505f82d4))

## [0.244.1](https://github.com/getmilpa/app-runtime/compare/v0.244.0...v0.244.1) (2026-12-20)


### Bug Fixes

* **app-runtime:** refuse invalid secret overlays before replacing credentials ([#932](https://github.com/getmilpa/app-runtime/issues/932)) ([6f1c76a](https://github.com/getmilpa/app-runtime/commit/6f1c76acf5dd4aff7593020a76e540426689c138))

## [0.244.0](https://github.com/getmilpa/app-runtime/compare/v0.243.1...v0.244.0) (2026-12-19)

### Features

* Preview a starter recipe with `php bin/coa recipe:plan --recipe=api-sql-auth --json`. Review the plan and run the `next` command to sign and apply it in a single invocation. A fresh application can do this without installing `milpa/agent`.
* Bind approval to the current recipe, foundation state, requirements and work. If the inputs change, request a new plan. Each step still checks its authority and effects.
* Install missing capabilities together in a temporary stage. Composer runs at most once for production and once for development. Production-only installations stay production-only.
* Omit `--plan` to keep the existing session and per-step consent flow.

## [0.243.1](https://github.com/getmilpa/app-runtime/compare/v0.243.0...v0.243.1) (2026-12-19)

### Features

* Set `agent.ledger.writeV2` to `true` to opt in to v2 session writes after all readers support mixed logs. The default remains v1. Inspect the effective mode with `php bin/coa config --json`.

## [0.243.0](https://github.com/getmilpa/app-runtime/compare/v0.242.10...v0.243.0) (2026-12-19)

### Features

* Preserve projected replay when a broadcaster wraps the event store. Stores without native projection can still supply a projected view.
* Return an indeterminate judgment with `corrupt_event_evidence` when session evidence cannot be decoded. Leave the damaged ledger untouched.
* Read original and versioned session records. New records still use the original format by default.
* When present, the supported minimum versions are `milpa/event-store` 0.6, `milpa/agent` 0.55, `milpa/agent-workspace` 0.97 and `milpa/admin` 0.39.

## [0.242.10](https://github.com/getmilpa/app-runtime/compare/v0.242.9...v0.242.10) (2026-12-19)

### Bug Fixes

* Starting a multipart implementation without a workspace selector now keeps the trial open for subsequent steps. Reopen the same workspace to append, amend or finish the implementation before promotion.
* Promotion checks staging against the recorded trial steps. A single attributed draft can still be handed off. A mixed change, an unverified draft or a PHP file with a remaining staging sibling blocks promotion.
* Host changes check the original bytes, verify each write or removal and report incomplete restoration if recovery fails. Existing permission checks still apply.

## [0.242.9](https://github.com/getmilpa/app-runtime/compare/v0.242.8...v0.242.9) (2026-12-19)

### Bug Fixes

* Verify removal of a staged PHP file against its trial history, the normalized PHP bytes and the actual workspace. An inline write that deletes staging without a valid receipt now leaves the candidate indeterminate.
* Preserve existing finish receipts and recognize a verified cleanup when PHP was already identical. A trial with no pending changes offers no promotion.

## [0.242.8](https://github.com/getmilpa/app-runtime/compare/v0.242.7...v0.242.8) (2026-12-19)

### Features

* Verify the official capability index with its pinned Ed25519 key. Custom registries require an explicit key.
* Preserve the signed document during refresh and recheck it on every read. A failed refresh keeps the last valid snapshot and identifies any unverified fallback.
* Report the signer, snapshot age, provenance and release evidence. HTTP refresh requires confirmation.

## [0.242.7](https://github.com/getmilpa/app-runtime/compare/v0.242.6...v0.242.7) (2026-12-18)

### Bug Fixes

* Open file-backed sessions through the agent's read policy when available. Direct promotion and agent operations share the validated reader for the same application root. Registered stores and per-invocation broadcasts keep their existing behavior.
* Keep signed answers within the existing memory limit on long, repetitive session histories. Earlier agent packages still use the original file reader.

## [0.242.6](https://github.com/getmilpa/app-runtime/compare/v0.242.5...v0.242.6) (2026-12-18)

### Bug Fixes

* Trial copies and promotion checks now ignore root-level PHPUnit, PHPStan and PHP CS Fixer caches, including entries in older manifests. Changes to application files still invalidate stale proposals.
* New requests reopen work that the house had already verified. Simple continuations and automatic notices preserve the existing observation.
* When a request omits the package name, the built-in `capabilities:enable` operation asks once to confirm the package and authorize that exact call. A preview never authorizes an installation.
* The system prompt clarifies how to confirm live behavior and read secrets through `Config`. It also explains how to list declared secret paths without exposing their values.

## [0.242.5](https://github.com/getmilpa/app-runtime/compare/v0.242.4...v0.242.5) (2026-12-18)


### Bug Fixes

* Confined work, trials and boot checks can use trusted PHP extensions loaded through a custom `PHP_INI_SCAN_DIR`. This restores PDO SQLite for migrations and for PHP subprocesses launched inside the sandbox.
* The launcher builds a read-only configuration from trusted module paths, masks custom scan directories and keeps the host environment, other INI settings and neighboring files out of the sandbox.


## [0.242.4](https://github.com/getmilpa/app-runtime/compare/v0.242.3...v0.242.4) (2026-12-18)


### Bug Fixes

* **agent:** let unsigned terminal calls such as `plugins_register` run in a disposable trial while preserving scope checks, schema validation, rate limits and execution hooks. Promoting the resulting diff still requires human approval.
* **agent:** stop the call if the planned trial becomes unavailable before execution, keeping the host unchanged.


## [0.242.3](https://github.com/getmilpa/app-runtime/compare/v0.242.2...v0.242.3) (2026-12-18)


### Bug Fixes

* **foundation:** verify atomic persistence of `foundation.json` and founding acta with rollback on partial write failure
* **agent:** route confined trials and domain work through the single `ToolRegistry::executeWith()` pre-dispatch pipeline (closed-schema validation, policy authorization, rate limiting, confirmation, and `tool.executing` hooks)
* **agent:** inherit ancestor `removedOptions` monotonically into spawned sub-agent sessions (`inherited-from-parent`)
* **agent:** add `agent.requireConfinement` and fail closed on explicit confinement requirements when Bubblewrap is unavailable
* **console:** delegate `Application::all()` to `Operations::all()` so borrowed effect ceilings stay consistent across CLI, MCP, and HTTP
* **agent:** preserve Anthropic Messages `content_blocks` (`tool_result`) parity in `DiagnosticJudge` and enforce word/identifier boundaries in `TargetNameMatcher`

### Code Refactoring

* **agent:** extract `ForwardingToolRegistry`, `TrialCallOutcome`, `SubAgentBriefBuilder`, `TargetNameMatcher`, `ConfinementResolver`, `SessionTextPager`, and `LockedJsonStore` collaborators

## [0.242.2](https://github.com/getmilpa/app-runtime/compare/v0.242.1...v0.242.2) (2026-12-17)


### Bug Fixes

* **capabilities:** preserve `--no-dev` production installs, handle locked dev-only capabilities under `COMPOSER_NO_DEV=1` atomically and idempotently, and restore manifests on undelivered installs
* **web:** evaluate `visibleWhen` (`hasScope`) per request on ordinary house words and fail closed on word version drift

### Code Refactoring

* **capabilities:** extract `CapabilityComposerManifest`, `CapabilityInstallPolicy`, `CapabilityRelyingParty`, and `CapabilityRequirementPlanner` collaborators from `Capabilities`

## [0.242.1](https://github.com/getmilpa/app-runtime/compare/v0.242.0...v0.242.1) (2026-12-17)


### Bug Fixes

* sync `composer.lock` `content-hash` after widening first-party pins ([#905](https://github.com/getmilpa/app-runtime/issues/905)) ([9baab00](https://github.com/getmilpa/app-runtime/commit/9baab00))

## [0.242.0](https://github.com/getmilpa/app-runtime/compare/v0.241.1...v0.242.0) (2026-12-17)


### Features

* add `recipe:list`, parent word re-validation, and composable UI trials ([#903](https://github.com/getmilpa/app-runtime/issues/903)) ([d249bf6](https://github.com/getmilpa/app-runtime/commit/d249bf6))

## [0.241.1](https://github.com/getmilpa/app-runtime/compare/v0.241.0...v0.241.1) (2026-12-17)


### Bug Fixes

* emit JSON error document on boot failures when `--json` is passed ([#901](https://github.com/getmilpa/app-runtime/issues/901)) ([59b8c82](https://github.com/getmilpa/app-runtime/commit/59b8c82))

## [0.241.0](https://github.com/getmilpa/app-runtime/compare/v0.240.0...v0.241.0) (2026-12-16)


### Features

* allow disabling Authorization embedding in live boot HTML ([#899](https://github.com/getmilpa/app-runtime/issues/899)) ([adf3d44](https://github.com/getmilpa/app-runtime/commit/adf3d444bd6652c789e534c2119f612c2408268f))

## [0.240.0](https://github.com/getmilpa/app-runtime/compare/v0.239.2...v0.240.0) (2026-12-16)


### Features

* emit full SafeThemeMorph HTML attributes for @milpa/design 0.10.0 ([#897](https://github.com/getmilpa/app-runtime/issues/897)) ([266c07a](https://github.com/getmilpa/app-runtime/commit/266c07aa5a82098b9a892af1f3ee119838d4ffec))

## [0.239.2](https://github.com/getmilpa/app-runtime/compare/v0.239.1...v0.239.2) (2026-12-16)


### Bug Fixes

* harden outbound mutation consent, pause redaction, admission cards, and UI scope predicates ([#895](https://github.com/getmilpa/app-runtime/issues/895)) ([663da95](https://github.com/getmilpa/app-runtime/commit/663da955df5c92aaa107e7f5aecbd94943ae62ba))

## [0.239.1](https://github.com/getmilpa/app-runtime/compare/v0.239.0...v0.239.1) (2026-12-16)


### Bug Fixes

* **resident:** seat Dynamic UI v2 scopes and allow resident proposal:raise ([#893](https://github.com/getmilpa/app-runtime/issues/893)) ([559455d](https://github.com/getmilpa/app-runtime/commit/559455d82c81d2a6b50fa5dfe3f2f4f3f52764e3))

## [0.239.0](https://github.com/getmilpa/app-runtime/compare/v0.238.0...v0.239.0) (2026-12-16)


### Features

* add ComponentWords v2, SafeThemeMorph operations, and Dynamic UI v2 primitives wiring ([#891](https://github.com/getmilpa/app-runtime/issues/891)) ([1b18d40](https://github.com/getmilpa/app-runtime/commit/1b18d40a7df8e3ad2796df018ab5025d0db71015))

## [0.238.0](https://github.com/getmilpa/app-runtime/compare/v0.237.0...v0.238.0) (2026-12-16)


### Features

* **proposals:** add append-only agent proposal channel (Wave E) and consolidate core support (Wave D) ([#889](https://github.com/getmilpa/app-runtime/issues/889)) ([23cdf85](https://github.com/getmilpa/app-runtime/commit/23cdf85e1c238e4c8965d83bdd7887103e4aae31))

## [0.237.0](https://github.com/getmilpa/app-runtime/compare/v0.236.0...v0.237.0) (2026-12-16)


### Features

* **discoverability:** open SkillRegistry to milpa capability skills, harden CapabilityIndex with stability/marketplace@1, wire doctor warnings, and enrich house:context ([#888](https://github.com/getmilpa/app-runtime/issues/888)) ([53d72ce](https://github.com/getmilpa/app-runtime/commit/53d72ce0edcebd6d6b5576891165c770b71fcb48))
* **live:** wire all 20 built-in components, previews, renderTargets, nested layoutState/sources, and GovernedActionOperationInvoker ([#886](https://github.com/getmilpa/app-runtime/issues/886)) ([796198d](https://github.com/getmilpa/app-runtime/commit/796198df0522937e75b23eb45cc2ccf02c2fe30f))

## [0.236.0](https://github.com/getmilpa/app-runtime/compare/v0.235.1...v0.236.0) (2026-12-16)


### Features

* **app-runtime:** add AppKernel unified boot/HTTP pipeline and wire dispatcher across all surfaces ([#884](https://github.com/getmilpa/app-runtime/issues/884)) ([e94ef8d](https://github.com/getmilpa/app-runtime/commit/e94ef8db6a680689a1a94f628ccf779cd8096d42))

## [0.235.1](https://github.com/getmilpa/app-runtime/compare/v0.235.0...v0.235.1) (2026-12-15)


### Bug Fixes

* **trial:** refuse promoting unfinished .milpa-part staging files ([#882](https://github.com/getmilpa/app-runtime/issues/882)) ([9316b31](https://github.com/getmilpa/app-runtime/commit/9316b311694c2fdcb82a10bceef8a1b9ea3a3c3a))

## [0.235.0](https://github.com/getmilpa/app-runtime/compare/v0.234.0...v0.235.0) (2026-12-15)


### Features

* **capabilities:** register milpa/forms and milpa/roadrunner on offline floor ([#880](https://github.com/getmilpa/app-runtime/issues/880)) ([d194072](https://github.com/getmilpa/app-runtime/commit/d194072dc4c1fc24c749f92d1eaaa3e20cede110))

## [0.234.0](https://github.com/getmilpa/app-runtime/compare/v0.233.0...v0.234.0) (2026-12-15)


### Features

* **capabilities:** install dev-only capabilities with --dev, wire phpstan.neon, and keep multipart staging open in composable workspaces ([#877](https://github.com/getmilpa/app-runtime/issues/877)) ([79a3a1b](https://github.com/getmilpa/app-runtime/commit/79a3a1b3b36fbe25aa4a53eb8f11f96b618d8b96))
* **capabilities:** register Wave 2 opt-in capabilities on the offline floor ([#879](https://github.com/getmilpa/app-runtime/issues/879)) ([de515b4](https://github.com/getmilpa/app-runtime/commit/de515b4115a6de58403a72ae687cc2b57814beef))

## [0.233.0](https://github.com/getmilpa/app-runtime/compare/v0.232.0...v0.233.0) (2026-12-15)


### Features

* **capabilities:** register Ola 1 opt-in capabilities on the offline floor ([#875](https://github.com/getmilpa/app-runtime/issues/875)) ([e9aff0a](https://github.com/getmilpa/app-runtime/commit/e9aff0ada24dcc3d0e58ea30bc27607720ad1a3e))

## [0.232.0](https://github.com/getmilpa/app-runtime/compare/v0.231.0...v0.232.0) (2026-12-14)


### Features

* add milpa/filtered-queries to offline capability floor ([#873](https://github.com/getmilpa/app-runtime/issues/873)) ([6027072](https://github.com/getmilpa/app-runtime/commit/60270725cf7cd74abb702d527cb5103eb248f02b))

## [0.231.0](https://github.com/getmilpa/app-runtime/compare/v0.230.2...v0.231.0) (2026-12-14)


### Features

* add milpa/state-machine to offline capability floor ([#870](https://github.com/getmilpa/app-runtime/issues/870)) ([834e19d](https://github.com/getmilpa/app-runtime/commit/834e19d0d19455f016901472353ed960953ab4c8))

## [0.230.2](https://github.com/getmilpa/app-runtime/compare/v0.230.1...v0.230.2) (2026-12-13)


### Bug Fixes

* infer unique granted plugin for filtered tests and unify Anthropic model resolution ([#868](https://github.com/getmilpa/app-runtime/issues/868)) ([272f868](https://github.com/getmilpa/app-runtime/commit/272f8680013ff6ac47585bd570f8129235b32006))

## [0.230.1](https://github.com/getmilpa/app-runtime/compare/v0.230.0...v0.230.1) (2026-12-13)


### Bug Fixes

* support recorded proposal repair inside composable trial workspaces ([#866](https://github.com/getmilpa/app-runtime/issues/866)) ([73aaa56](https://github.com/getmilpa/app-runtime/commit/73aaa5683d1b77b007314bbe0b84ea52f84a85aa))

## [0.230.0](https://github.com/getmilpa/app-runtime/compare/v0.229.2...v0.230.0) (2026-12-13)


### Features

* infer scoped test plugin path from bound workspace or plugin option ([#864](https://github.com/getmilpa/app-runtime/issues/864)) ([4e05c92](https://github.com/getmilpa/app-runtime/commit/4e05c92e8fab2718214f2df97ca138791cc55e91))

## [0.229.2](https://github.com/getmilpa/app-runtime/compare/v0.229.1...v0.229.2) (2026-12-13)


### Bug Fixes

* **agent:** re-observe booted plugins on milpa.lock and sharpen refused_all guidance ([#862](https://github.com/getmilpa/app-runtime/issues/862)) ([274bf02](https://github.com/getmilpa/app-runtime/commit/274bf02fbc8675054d6694102d4f146b3a926d57))

## [0.229.1](https://github.com/getmilpa/app-runtime/compare/v0.229.0...v0.229.1) (2026-12-12)


### Bug Fixes

* **agent:** trigger refused_all only when no mutating pass answered ([#860](https://github.com/getmilpa/app-runtime/issues/860)) ([c17946a](https://github.com/getmilpa/app-runtime/commit/c17946a7c9d93a9b91fb41fb2decd8785f496f69))

## [0.229.0](https://github.com/getmilpa/app-runtime/compare/v0.228.1...v0.229.0) (2026-12-12)


### Features

* tolerate broken user plugins for trial repairs and flag dead mutating capabilities ([#858](https://github.com/getmilpa/app-runtime/issues/858)) ([1855b4b](https://github.com/getmilpa/app-runtime/commit/1855b4b1a4c3046404346c03885976b769fa6cbb))

## [0.228.1](https://github.com/getmilpa/app-runtime/compare/v0.228.0...v0.228.1) (2026-12-12)


### Bug Fixes

* withhold ephemeral authorizations from trial copies and exempt trial-born edits ([#856](https://github.com/getmilpa/app-runtime/issues/856)) ([a6a46f6](https://github.com/getmilpa/app-runtime/commit/a6a46f61d671599647bc00cc0733134f2f7c2f57))

## [0.228.0](https://github.com/getmilpa/app-runtime/compare/v0.227.1...v0.228.0) (2026-12-12)


### Features

* support composable authoring trials and chained-id capability exercise ([#854](https://github.com/getmilpa/app-runtime/issues/854)) ([5bc214e](https://github.com/getmilpa/app-runtime/commit/5bc214e489cbfb401b4a96d9d7976107ba645d0f))

## [0.227.1](https://github.com/getmilpa/app-runtime/compare/v0.227.0...v0.227.1) (2026-12-10)


### Bug Fixes

* **config:** keep UTF-8 character boundaries in StreamingSecretRedaction and isolate live progress broadcast failures ([43dbbf7](https://github.com/getmilpa/app-runtime/commit/43dbbf7aa69c71f74103e3b2ab3c459b7429e26a))
* **config:** keep UTF-8 character boundaries in StreamingSecretRedaction and isolate live progress broadcast failures ([565f1aa](https://github.com/getmilpa/app-runtime/commit/565f1aa0b0667a5e1afce57de71d69633ecb49bc))

## [0.227.0](https://github.com/getmilpa/app-runtime/compare/v0.226.1...v0.227.0) (2026-12-10)


### Features

* **signer:** support TCP loopback endpoint descriptor for macOS Docker Desktop (greenhouse decisions/0646) ([#850](https://github.com/getmilpa/app-runtime/issues/850)) ([6d11f10](https://github.com/getmilpa/app-runtime/commit/6d11f103b0592b35445701f768ba723fb177d521))

## [0.226.1](https://github.com/getmilpa/app-runtime/compare/v0.226.0...v0.226.1) (2026-12-10)


### Bug Fixes

* **auth:** require agent:read scope on agent:observe and session:owner ([2ca329d](https://github.com/getmilpa/app-runtime/commit/2ca329d2d11f6a3ab3523dc3a3816e277e3b1bc7))
* **auth:** require agent:read scope on agent:observe and session:owner ([e7f56d7](https://github.com/getmilpa/app-runtime/commit/e7f56d7fdc01abd2e7427c575d770f1973f6fd17))
* **trial:** record trial_promoted in the consenting session, one writer per door (greenhouse decisions/0640) ([bea5b25](https://github.com/getmilpa/app-runtime/commit/bea5b255d307abbb3bf829f1e84e0ce5361d49cf))
* **trial:** record trial_promoted in the consenting session, one writer per door (greenhouse decisions/0640) ([ed3f495](https://github.com/getmilpa/app-runtime/commit/ed3f495fc039c3fdbef0954e315e36c3ac4802f5))
* **trial:** skip withdrawn promotion questions, clarify no, and record trial_discarded (greenhouse decisions/0641) ([2110eca](https://github.com/getmilpa/app-runtime/commit/2110eca4f59f87b4685e8af1f0131256698b4c66))
* **trial:** skip withdrawn promotion questions, clarify no, and record trial_discarded (greenhouse decisions/0641) ([ac865ff](https://github.com/getmilpa/app-runtime/commit/ac865ff436dfe1410d3cd78acb4543c5adc3c283))

## [0.226.0](https://github.com/getmilpa/app-runtime/compare/v0.225.1...v0.226.0) (2026-11-20)


### Features

* add caller-owned finite report tasks ([88da763](https://github.com/getmilpa/app-runtime/commit/88da76384285af1a9d5759c30fa59b5be5ef0f1f))
* add caller-owned finite report tasks (greenhouse E1248) ([c3e2282](https://github.com/getmilpa/app-runtime/commit/c3e228268900b4b6023766e80b7502ed54bd85d0))

## [0.225.1](https://github.com/getmilpa/app-runtime/compare/v0.225.0...v0.225.1) (2026-11-20)


### Bug Fixes

* **agent:** isolate ordinary session tool projections ([a84cc4e](https://github.com/getmilpa/app-runtime/commit/a84cc4eb576190320dae9ba2159759f6949ffb0a))
* **agent:** isolate ordinary session tool projections ([f858eb7](https://github.com/getmilpa/app-runtime/commit/f858eb7e9114445ec955d1d42430b103a6b451f6))

## [0.225.0](https://github.com/getmilpa/app-runtime/compare/v0.224.0...v0.225.0) (2026-11-19)


### Features

* let residents report session-bound house debt ([128aa2f](https://github.com/getmilpa/app-runtime/commit/128aa2f61aa8272afec8cec05cdc6dc4a6bb23d7))
* let residents report session-bound house debt ([0f36e63](https://github.com/getmilpa/app-runtime/commit/0f36e6350ab31612d40ba30a873d57aa3982facf))

## [0.224.0](https://github.com/getmilpa/app-runtime/compare/v0.223.0...v0.224.0) (2026-11-15)


### Features

* **agent:** an answer names what it was shown; the terminal shows what a promotion lands (greenhouse decisions/0628, 0633) ([#834](https://github.com/getmilpa/app-runtime/issues/834)) ([8fccc74](https://github.com/getmilpa/app-runtime/commit/8fccc74acb6ee3aa81821ab779a88db898059b23))
* **sequence:** a paused run names the question it waits on (greenhouse decisions/0633) ([#835](https://github.com/getmilpa/app-runtime/issues/835)) ([7f2e0ef](https://github.com/getmilpa/app-runtime/commit/7f2e0ef13bcf0a9010534d563bf314217d5d070b))


### Bug Fixes

* **agent:** a promotion copies only the bytes a person said yes to (greenhouse decisions/0628) ([#832](https://github.com/getmilpa/app-runtime/issues/832)) ([2e6b8fe](https://github.com/getmilpa/app-runtime/commit/2e6b8fec692282534f26cdca7aa93aa771a4ede9))
* **agent:** a surfaced promotion carries a person’s approval (greenhouse decisions/0634) ([#836](https://github.com/getmilpa/app-runtime/issues/836)) ([86f73f9](https://github.com/getmilpa/app-runtime/commit/86f73f968b2849eac5b8d3cb798cf088923ca192))

## [0.223.0](https://github.com/getmilpa/app-runtime/compare/v0.222.4...v0.223.0) (2026-11-13)


### Features

* **agent:** a promotion lands only the content a person said yes to (greenhouse decisions/0628) ([#830](https://github.com/getmilpa/app-runtime/issues/830)) ([febea18](https://github.com/getmilpa/app-runtime/commit/febea18d0c4b9b4232beb084075e8148987e7111))

## [0.222.4](https://github.com/getmilpa/app-runtime/compare/v0.222.3...v0.222.4) (2026-11-13)


### Bug Fixes

* a process is inside a trial by what its room shows, not by what it is told (greenhouse decisions/0631) ([#828](https://github.com/getmilpa/app-runtime/issues/828)) ([2f88395](https://github.com/getmilpa/app-runtime/commit/2f8839566840e41059a678d7a76ac91a38e9af7e))

## [0.222.3](https://github.com/getmilpa/app-runtime/compare/v0.222.2...v0.222.3) (2026-11-12)


### Bug Fixes

* a copy of the house never carries what a trial's link points at (greenhouse decisions/0632) ([#827](https://github.com/getmilpa/app-runtime/issues/827)) ([45d7806](https://github.com/getmilpa/app-runtime/commit/45d780699b52efe8e2f7f5d065e74ea390ebcb69))
* enabling a capability takes a person's acceptance of an unconfined boot, on the console (greenhouse decisions/0630) ([#825](https://github.com/getmilpa/app-runtime/issues/825)) ([b728d41](https://github.com/getmilpa/app-runtime/commit/b728d419a6ca626f4e62171145f07fcec0d9ad76))

## [0.222.2](https://github.com/getmilpa/app-runtime/compare/v0.222.1...v0.222.2) (2026-11-12)


### Bug Fixes

* a confined process boots the live wire with a key of its own (greenhouse evidence/1211) ([#822](https://github.com/getmilpa/app-runtime/issues/822)) ([ea692e6](https://github.com/getmilpa/app-runtime/commit/ea692e6f534a1c21cbf92a98adbbe22a3aaa1212))
* a confined process starts from nothing of its launcher (greenhouse decisions/0629) ([#824](https://github.com/getmilpa/app-runtime/issues/824)) ([35af654](https://github.com/getmilpa/app-runtime/commit/35af6543fd0f2c0988cf271fc833c21157dbfec9))
* a screen that declares nothing lists nothing, and the house does not close on it (greenhouse evidence/1211) ([#823](https://github.com/getmilpa/app-runtime/issues/823)) ([9fee2a5](https://github.com/getmilpa/app-runtime/commit/9fee2a5393d40af5212e5f9fe5047be5802d526f))
* code nobody applied yet runs confined at every door (greenhouse decisions/0626) ([#820](https://github.com/getmilpa/app-runtime/issues/820)) ([03a3ac0](https://github.com/getmilpa/app-runtime/commit/03a3ac0b158e19a85032911977234759abd191fa))
* no copy of the house carries its books of who may do what (greenhouse decisions/0625) ([#818](https://github.com/getmilpa/app-runtime/issues/818)) ([73ba1c9](https://github.com/getmilpa/app-runtime/commit/73ba1c92f2070f84d9c0226b28c6585694e85b2a))
* what Composer stages boots confined, and only a person accepts an unconfined boot (greenhouse decisions/0627) ([#821](https://github.com/getmilpa/app-runtime/issues/821)) ([9bb0a86](https://github.com/getmilpa/app-runtime/commit/9bb0a86d8ec9c0327aa94b799341d3190f60d6c2))

## [0.222.1](https://github.com/getmilpa/app-runtime/compare/v0.222.0...v0.222.1) (2026-11-04)


### Bug Fixes

* a pattern that judges a whole value ends at the end ([#812](https://github.com/getmilpa/app-runtime/issues/812)) ([3e935ab](https://github.com/getmilpa/app-runtime/commit/3e935abc2d668bf504bf2f5626d30fe9f3ee9bfd))
* quote shell arguments byte for byte, whatever the locale ([#810](https://github.com/getmilpa/app-runtime/issues/810)) ([b299a66](https://github.com/getmilpa/app-runtime/commit/b299a669be6b1b29d3c4a4b97dac48c3a5a7cb9b))
* the low findings of the anchors review ([#813](https://github.com/getmilpa/app-runtime/issues/813)) ([b1c0795](https://github.com/getmilpa/app-runtime/commit/b1c0795d19099bebb68431383b8a15aeaeccfe9c))

## [0.222.0](https://github.com/getmilpa/app-runtime/compare/v0.221.3...v0.222.0) (2026-10-14)


### Features

* the house judges a standing grant before a seat's act (greenhouse decisions/0615) ([#797](https://github.com/getmilpa/app-runtime/issues/797)) ([8a4896e](https://github.com/getmilpa/app-runtime/commit/8a4896ea4d84d8307d9f4e370075494d6ea93ad5))

## [0.221.3](https://github.com/getmilpa/app-runtime/compare/v0.221.2...v0.221.3) (2026-10-14)


### Bug Fixes

* **trial:** confine the escape surface — environment, host sockets, /proc, IPC, session, and the shell's authority ([#807](https://github.com/getmilpa/app-runtime/issues/807)) ([cb6e728](https://github.com/getmilpa/app-runtime/commit/cb6e728cf7cc09542499acab0bd22228231063e5))

## [0.221.2](https://github.com/getmilpa/app-runtime/compare/v0.221.1...v0.221.2) (2026-10-13)


### Miscellaneous Chores

* re-cut 0.221.2 ([#805](https://github.com/getmilpa/app-runtime/issues/805)) ([ef9e197](https://github.com/getmilpa/app-runtime/commit/ef9e197b78e306195de16594a6326e396539b975))

## [0.221.1](https://github.com/getmilpa/app-runtime/compare/v0.221.0...v0.221.1) (2026-10-13)


### Bug Fixes

* a trial and confined work do not read the house's bearer-credential stores ([#802](https://github.com/getmilpa/app-runtime/issues/802)) ([2751232](https://github.com/getmilpa/app-runtime/commit/27512324df84a6cfef6f68d9e87f7cef7971f648))

## [0.221.0](https://github.com/getmilpa/app-runtime/compare/v0.220.2...v0.221.0) (2026-10-13)


### ⚠ BREAKING CHANGES

* three things stop working on purpose. (1) A token minted with no scopes no longer opens anything a scope guards, at the terminal, over `coa mcp`, in `coa shell`, in `coa chat` or on the agent's leg: revoke it and mint one that names its scopes — `token:new --actor=<who> --scopes='["<scope>"]' --sign`; `*`, asked for by name, still grants every one. (2) In `coa shell` and `coa chat` a presented token is held to the scopes each operation declares: a token that drives the chat needs `agent:run`, and `agent:answer` to answer what a turn stops to ask — mint one that holds them. (3) `identity:invite`, `token:new`, `token:list` and `token:revoke` refuse a flag they do not declare and a word given with no flag: say the declared flag (`--scopes=…`) and drop what the operation never took (`--expires=…`; tokens have no expiry).

### Bug Fixes

* a refused invitation offers no button whoever writes the ceremony's words, and its page says what it is (greenhouse decisions/0617) ([#801](https://github.com/getmilpa/app-runtime/issues/801)) ([b016486](https://github.com/getmilpa/app-runtime/commit/b0164863c7afd0e43f8deccca160000696f2758c))
* a token minted with no scopes holds none — it was read as every scope (greenhouse decisions/0616) ([#800](https://github.com/getmilpa/app-runtime/issues/800)) ([69a3757](https://github.com/getmilpa/app-runtime/commit/69a3757748bba50256366df13f21a56682f696f6))
* an invitation that admits nobody offers no button, and says why where it would be ([#798](https://github.com/getmilpa/app-runtime/issues/798)) ([e1bfecc](https://github.com/getmilpa/app-runtime/commit/e1bfecc66d17b75e0d9c8ed913e3654f47416a2f))

## [0.220.2](https://github.com/getmilpa/app-runtime/compare/v0.220.1...v0.220.2) (2026-10-11)


### Bug Fixes

* no comment or fixture carries a user name, a private address or a lab key (greenhouse evidence/1192) ([#796](https://github.com/getmilpa/app-runtime/issues/796)) ([8f65b3f](https://github.com/getmilpa/app-runtime/commit/8f65b3f8590914737c515bc11609aa450f636fb9))
* no comment or fixture names a lab machine (greenhouse evidence/1144) ([#794](https://github.com/getmilpa/app-runtime/issues/794)) ([cd85806](https://github.com/getmilpa/app-runtime/commit/cd858062c6a7c16a2d68d14f40defa208e5776f0))

## [0.220.1](https://github.com/getmilpa/app-runtime/compare/v0.220.0...v0.220.1) (2026-10-10)


### Bug Fixes

* the runtime admits no milpa/console older than the one its host signer is written against (greenhouse evidence/1191) ([#792](https://github.com/getmilpa/app-runtime/issues/792)) ([ce4fd00](https://github.com/getmilpa/app-runtime/commit/ce4fd00ca8ec786ce2b604bf37b1c5b6bdae9604))

## [0.220.0](https://github.com/getmilpa/app-runtime/compare/v0.219.2...v0.220.0) (2026-10-10)


### Features

* a contained house signs through the host, holding no key (decisions/0611) ([#789](https://github.com/getmilpa/app-runtime/issues/789)) ([ea1ea97](https://github.com/getmilpa/app-runtime/commit/ea1ea97172eabb373a39205fea9e660a792856e1))

## [0.219.2](https://github.com/getmilpa/app-runtime/compare/v0.219.1...v0.219.2) (2026-10-10)


### Bug Fixes

* a child that has ended is answered then — the house no longer waits on a pipe that a process left behind still holds ([#790](https://github.com/getmilpa/app-runtime/issues/790)) ([4288d9c](https://github.com/getmilpa/app-runtime/commit/4288d9c05f6c11f2a84d5f7aeeb73a0044843d6c))
* a declared house is said as declared, not checked — the doctor is never silent about it, and tells a missing bubblewrap from one that is refused ([#787](https://github.com/getmilpa/app-runtime/issues/787)) ([4deae03](https://github.com/getmilpa/app-runtime/commit/4deae03c93e3741fe6119776b7c85329efbf9ac4))

## [0.219.1](https://github.com/getmilpa/app-runtime/compare/v0.219.0...v0.219.1) (2026-10-10)


### Bug Fixes

* a client that pipes its messages in and closes its end still gets its answers ([#784](https://github.com/getmilpa/app-runtime/issues/784)) ([9df9db8](https://github.com/getmilpa/app-runtime/commit/9df9db864394ffca1374196bbaec1b2657ae1ecd))
* a name that is no command is answered with the ones near it ([#785](https://github.com/getmilpa/app-runtime/issues/785)) ([920d5cd](https://github.com/getmilpa/app-runtime/commit/920d5cd2772fbeb9974d2cb72c6815cffe4f30fb))
* the in-trial boot check does not nest a confinement (0.219.0 regression) ([#783](https://github.com/getmilpa/app-runtime/issues/783)) ([aa99503](https://github.com/getmilpa/app-runtime/commit/aa99503101ef29a4dc0571f9472c59ad09029cff))

## [0.219.0](https://github.com/getmilpa/app-runtime/compare/v0.218.0...v0.219.0) (2026-10-10)


### Features

* a house says whether it runs contained, and the doctor names what contains what an agent runs in it (greenhouse decisions/0607) ([#779](https://github.com/getmilpa/app-runtime/issues/779)) ([6206d57](https://github.com/getmilpa/app-runtime/commit/6206d57cc18e32fd0816029117e0ef8a8018b860))
* the boot check of unapplied code runs as a trial (decisions/0607) ([#781](https://github.com/getmilpa/app-runtime/issues/781)) ([c0a46b5](https://github.com/getmilpa/app-runtime/commit/c0a46b5f71958eb03e779ec1ec88d197b83895ca))


### Bug Fixes

* the closure waits on a call whose admission is suspended, and a grant lifts every pending refusal of the call it was given for (greenhouse decisions/0599) ([#782](https://github.com/getmilpa/app-runtime/issues/782)) ([a74be80](https://github.com/getmilpa/app-runtime/commit/a74be8023756689a052a6daf281175db7888f0a7))

## [0.218.0](https://github.com/getmilpa/app-runtime/compare/v0.217.0...v0.218.0) (2026-10-09)


### Features

* who built a verb may rehearse it — the session that wrote it is handed what its call answered, and its leg goes on (greenhouse decisions/0605) ([#772](https://github.com/getmilpa/app-runtime/issues/772)) ([295f722](https://github.com/getmilpa/app-runtime/commit/295f72207d7e0932339c90b818a5bef5f3cf1fba))

## [0.217.0](https://github.com/getmilpa/app-runtime/compare/v0.216.1...v0.217.0) (2026-10-09)


### Features

* a person's session is told whose decision it is, and a model is not handed a whole credential (greenhouse decisions/0609) ([#775](https://github.com/getmilpa/app-runtime/issues/775)) ([561d7a9](https://github.com/getmilpa/app-runtime/commit/561d7a982f34fbe2f110822deca81b40ca2ef23c))

## [0.216.1](https://github.com/getmilpa/app-runtime/compare/v0.216.0...v0.216.1) (2026-10-09)


### Bug Fixes

* the house does not close on what it last saw throw — at the end of the leg it runs it again, and until then no record closes over it (greenhouse decisions/0605) ([#774](https://github.com/getmilpa/app-runtime/issues/774)) ([eac4339](https://github.com/getmilpa/app-runtime/commit/eac43391ad991ec08592417eae8635cf24350666))

## [0.216.0](https://github.com/getmilpa/app-runtime/compare/v0.215.0...v0.216.0) (2026-10-09)


### Features

* the model's own output is redacted too (answer + recorded stream) ([#771](https://github.com/getmilpa/app-runtime/issues/771)) ([877906f](https://github.com/getmilpa/app-runtime/commit/877906f41ab5789d4c8c14be913959f83169c9a8))

## [0.215.0](https://github.com/getmilpa/app-runtime/compare/v0.214.0...v0.215.0) (2026-10-09)


### Features

* a leg is told what its session left half done — read from what landed, said after the conversation (greenhouse decisions/0604) ([#766](https://github.com/getmilpa/app-runtime/issues/766)) ([bf55455](https://github.com/getmilpa/app-runtime/commit/bf55455c3285fce5946c22886e42a05703656ec5))
* after a pause for window or for steps the house goes on by itself, once, under a written cap (greenhouse decisions/0604) ([#769](https://github.com/getmilpa/app-runtime/issues/769)) ([ec9e462](https://github.com/getmilpa/app-runtime/commit/ec9e462df41cecdd7cb5ecce9320d2618a394ccf))
* before it closes on a capability, the house runs it once in a trial — and what throws does not close (greenhouse decisions/0605) ([#767](https://github.com/getmilpa/app-runtime/issues/767)) ([943ed80](https://github.com/getmilpa/app-runtime/commit/943ed8011d5df9fe3a3f662d80c4527712c8ad74))


### Bug Fixes

* what the house ran and threw is said to the session that wrote it — and kept as any tool's result is (greenhouse decisions/0605) ([#770](https://github.com/getmilpa/app-runtime/issues/770)) ([30a3250](https://github.com/getmilpa/app-runtime/commit/30a325065c5f2904278a85730bdaec7d9b10eeba))

## [0.214.0](https://github.com/getmilpa/app-runtime/compare/v0.213.1...v0.214.0) (2026-10-08)


### ⚠ BREAKING CHANGES

* a capability built in the house is in works — a seat holds `plugins.<X>:write`, and no seat uses its verbs — or admitted, never both. An admission now takes that permit from every seat. A house that admitted a capability while a seat still held its permit — every house that built and admitted on 0.213.0 — finds that capability in works after updating: its verbs are refused to every seat, the refusal and `identity:seats` say why, and one admission of any of its scopes closes the permit and puts them back. Changing an admitted capability afterwards takes a person's grant over the existing plugin, which suspends what was admitted until it is admitted again. Nothing is migrated.
* a session is offered only the tools whoever runs it can call: the ones none of whose declared scopes its caller holds are named in one line at the end of the system prompt instead of being sent with their contracts. A seat is still offered the verbs of a capability built in the house, admitted or not. A stalled session keeps its offer — the gate refuses a read instead of the read leaving the offer. And with milpa/ai-gateway 0.42.0 or later, whose loop tells its caller, a call to something that was not offered is kept in the session's log as a refused `session.tool_called` whose result says `not_offered`; with an older gateway nothing is kept. Whatever counted the tools of a `session.model_called`, expected a stalled offer to shrink, or read every refused call as one the door judged, has to follow.
* after a person says yes to a question the house asked about a call, the seat's next leg runs that call — also when the call lands — and the session no longer makes it again. In a seat's session the two questions about a call end with «If you say yes, the house runs it.», the notice after an admission says «that same call can run now», and the fact `session.call_resumed` can carry {question, asked, answered} instead of {seq, granted}: whatever matches a question's whole text, or reads `seq`/`granted` from that fact without checking, has to follow.

### Features

* a session is offered what its seat can call, and its offer does not move inside a leg (greenhouse decisions/0601) ([e1b48f6](https://github.com/getmilpa/app-runtime/commit/e1b48f669073e0e678e7df2aa5d183311068ac75))
* admitting a built capability closes its building permit — in works or admitted, never both (greenhouse decisions/0590) ([e844e22](https://github.com/getmilpa/app-runtime/commit/e844e229f4054997a7ee8074d4f7d220dfa66231))
* opening the works of a capability names, for that session, what is inside (greenhouse decisions/0602) ([#759](https://github.com/getmilpa/app-runtime/issues/759)) ([d8c0aa7](https://github.com/getmilpa/app-runtime/commit/d8c0aa7a335c21b3d0ab6601f6a0eb64611fdea2))
* the house applies the verified trial of an operation a person admitted ([#731](https://github.com/getmilpa/app-runtime/issues/731)) ([f7d5452](https://github.com/getmilpa/app-runtime/commit/f7d545258000086d2797d851c0e088305cb23cd5))
* the house closes a session of work on the receipts of what it executed itself (greenhouse decisions/0599) ([#755](https://github.com/getmilpa/app-runtime/issues/755)) ([87a32d2](https://github.com/getmilpa/app-runtime/commit/87a32d2893f7aa71542db78a40e580786630309e))
* what a person decided about a call, the house runs (greenhouse decisions/0600) ([7cd99a6](https://github.com/getmilpa/app-runtime/commit/7cd99a6e66180f6e3f6579fd9396bb53cb678eb5))


### Bug Fixes

* a verb is called on the terminal by the name it declares — an underscore separates only where nothing else does ([#760](https://github.com/getmilpa/app-runtime/issues/760)) ([6e762d3](https://github.com/getmilpa/app-runtime/commit/6e762d395fd81e4b2e328658e33110ff1ad9e143))
* the hint beside a refusal says where the cure is, when it is not in the file ([#758](https://github.com/getmilpa/app-runtime/issues/758)) ([4430bd9](https://github.com/getmilpa/app-runtime/commit/4430bd9c75d3efd4f712fced5e96931656eef724))
* the house asks for the panel that says what admitting closes and what a grant suspends ([#757](https://github.com/getmilpa/app-runtime/issues/757)) ([d3e1457](https://github.com/getmilpa/app-runtime/commit/d3e145798aa6223bd3d6d9749c190f1e56668b56))

## [0.213.1](https://github.com/getmilpa/app-runtime/compare/v0.213.0...v0.213.1) (2026-10-08)


### Bug Fixes

* a trial does not copy, and a confined call cannot read, the files that hold a secret ([#763](https://github.com/getmilpa/app-runtime/issues/763)) ([d3ece50](https://github.com/getmilpa/app-runtime/commit/d3ece5087177d71364b732ba966dd438a4dc3b9e))
* the contracts of plan, todo and token:revoke are in English ([#751](https://github.com/getmilpa/app-runtime/issues/751)) ([235e12b](https://github.com/getmilpa/app-runtime/commit/235e12b0864d3a6c9601de97a15744fbf4a025f0))

## [0.213.0](https://github.com/getmilpa/app-runtime/compare/v0.212.1...v0.213.0) (2026-10-08)


### ⚠ BREAKING CHANGES

* for a seat — a key the house enrolled — a verb of a capability built in the house (a plugin under its own `src/Plugins/`) runs only if a person admitted it with the contract it has today. A seat that ran such verbs by a word typed into its scopes, by a word every seat holds, or by none, is refused until then; nothing is migrated. The refusal says so, `identity:seats` lists what waits before a seat trips on it, and a person admits from Agent → Decisions (milpa/agent-workspace 0.90 or later) or with `identity:admit`. The terminal's operator, passkeys, tokens and the operations of packages are judged as before.

### Features

* a person admits a scope of a built capability without waiting for a refusal, by the digest of what was read (greenhouse decisions/0597) ([#740](https://github.com/getmilpa/app-runtime/issues/740)) ([a359982](https://github.com/getmilpa/app-runtime/commit/a359982b342acc644be39adaa4bbada339a4a2f2))
* a person takes back one admission, and the ledger keeps who did (greenhouse decisions/0590) ([#744](https://github.com/getmilpa/app-runtime/issues/744)) ([a793183](https://github.com/getmilpa/app-runtime/commit/a793183b8e7f31e3c545c723459117123b88c1d2))
* a verb of a capability built in the house runs for a seat only if a person admitted it (greenhouse decisions/0590) ([e209335](https://github.com/getmilpa/app-runtime/commit/e2093357ea51d84f97f65f00eb2def260a9b65ba))
* an agent's work in the domain runs in the house, confined to the state it declares ([#737](https://github.com/getmilpa/app-runtime/issues/737)) ([9eb598b](https://github.com/getmilpa/app-runtime/commit/9eb598bf7102e41a2309836ccb1f44fae9b9aa86))
* an edit on what the session itself brought into the house is not asked about (greenhouse decisions/0596) ([#745](https://github.com/getmilpa/app-runtime/issues/745)) ([f6ecc5e](https://github.com/getmilpa/app-runtime/commit/f6ecc5e35045367eff599673a47ea6cd87233696))
* the house closes on a capability it saw declared whole (greenhouse decisions/0595) ([#741](https://github.com/getmilpa/app-runtime/issues/741)) ([e3079d1](https://github.com/getmilpa/app-runtime/commit/e3079d1ff3cda0338abe697e85290a0710552b1b))


### Bug Fixes

* an example in what a session reads shows the form of the value, never a name ([#749](https://github.com/getmilpa/app-runtime/issues/749)) ([9196811](https://github.com/getmilpa/app-runtime/commit/919681142dfcffba2817498c39bda2af13e14a6b))
* the admission card says how this house runs a call, not how a house with confinement on would ([#747](https://github.com/getmilpa/app-runtime/issues/747)) ([9fd59e3](https://github.com/getmilpa/app-runtime/commit/9fd59e3961a944d94f85b3022957e9ad711cda1a))
* the house asks for the agent runtime that records where work ran, and the panel that admits and withdraws ([#748](https://github.com/getmilpa/app-runtime/issues/748)) ([1de2107](https://github.com/getmilpa/app-runtime/commit/1de21077d13a4a0aa36653d045e80936e9b12771))

## [0.212.1](https://github.com/getmilpa/app-runtime/compare/v0.212.0...v0.212.1) (2026-10-07)


### Bug Fixes

* the package ships no session log of its own ([#742](https://github.com/getmilpa/app-runtime/issues/742)) ([87b93f9](https://github.com/getmilpa/app-runtime/commit/87b93f9761b325bfc0302eae420e9ecb6754824a))

## [0.212.0](https://github.com/getmilpa/app-runtime/compare/v0.211.3...v0.212.0) (2026-10-07)


### Features

* skills travel with the package that owns their tools ([#736](https://github.com/getmilpa/app-runtime/issues/736)) ([015eaee](https://github.com/getmilpa/app-runtime/commit/015eaee802f8882d493d11c18bf370e8d0643dc1))


### Bug Fixes

* a refusal the house knows by reading says the step that is missing ([#735](https://github.com/getmilpa/app-runtime/issues/735)) ([1049dec](https://github.com/getmilpa/app-runtime/commit/1049decd7bd1b0aa286c2ffb6e53e8af4e57cdd5))

## [0.211.3](https://github.com/getmilpa/app-runtime/compare/v0.211.2...v0.211.3) (2026-10-07)


### Bug Fixes

* the key of a declared endpoint is a secret the house keeps ([#733](https://github.com/getmilpa/app-runtime/issues/733)) ([53579eb](https://github.com/getmilpa/app-runtime/commit/53579eb04d69fef4e13fb04eb2891ec65523af90))

## [0.211.2](https://github.com/getmilpa/app-runtime/compare/v0.211.1...v0.211.2) (2026-10-07)


### Bug Fixes

* a rehearsal is not evidence of the house ([#730](https://github.com/getmilpa/app-runtime/issues/730)) ([18e526c](https://github.com/getmilpa/app-runtime/commit/18e526c8d2b32444360b6f5d02ebd40d9093fb16))

## [0.211.1](https://github.com/getmilpa/app-runtime/compare/v0.211.0...v0.211.1) (2026-10-07)


### Bug Fixes

* a screen-served claim sees what the house observed ([#717](https://github.com/getmilpa/app-runtime/issues/717)) ([035d5ea](https://github.com/getmilpa/app-runtime/commit/035d5ea41df61663b9d17f5d2cdf348f6534b7dc))

## [0.211.0](https://github.com/getmilpa/app-runtime/compare/v0.210.0...v0.211.0) (2026-10-07)


### Features

* a grant resumes the call it was given for ([#712](https://github.com/getmilpa/app-runtime/issues/712)) ([90b5452](https://github.com/getmilpa/app-runtime/commit/90b545299b2314e495ba9a67f626f92362716b00))

## [0.210.0](https://github.com/getmilpa/app-runtime/compare/v0.209.1...v0.210.0) (2026-10-06)


### Features

* the receipt says what kind of thing was served, and the verdict says when the house did not read it ([#713](https://github.com/getmilpa/app-runtime/issues/713)) ([a0851c1](https://github.com/getmilpa/app-runtime/commit/a0851c1656b0f2205c6c3d129ebc9fb0c44dc86a))


### Bug Fixes

* a refusal only a person can lift ends the leg where it happened (greenhouse evidence/1113) ([#710](https://github.com/getmilpa/app-runtime/issues/710)) ([a3ba650](https://github.com/getmilpa/app-runtime/commit/a3ba65066c6be7eb658c3dd0ca7d4fea4201a265))
* the contract of work:claim-verified says which reference the session holds (greenhouse evidence/1116) ([#715](https://github.com/getmilpa/app-runtime/issues/715)) ([becbbaf](https://github.com/getmilpa/app-runtime/commit/becbbafb7dc4ee886d2018834f48baac1d532ede))
* the locators of recorded results ride after the conversation, and the system prompt stays the same ([#711](https://github.com/getmilpa/app-runtime/issues/711)) ([f2e6599](https://github.com/getmilpa/app-runtime/commit/f2e6599637b61fa2b0ef20c80ed11fc0b704515d))

## [0.209.1](https://github.com/getmilpa/app-runtime/compare/v0.209.0...v0.209.1) (2026-10-06)


### Bug Fixes

* house:context says the storage the house runs on, not the block its config spells ([#706](https://github.com/getmilpa/app-runtime/issues/706)) ([e434d02](https://github.com/getmilpa/app-runtime/commit/e434d02e8454f618263ddf78c038bd79f4d2b115))
* screen:observe asks the house in a process of its own, not the process that asks ([#705](https://github.com/getmilpa/app-runtime/issues/705)) ([e570140](https://github.com/getmilpa/app-runtime/commit/e570140ec8eb306f98e21e8e83e68e870d1a0621))
* the house closes only over a page that lists ([#704](https://github.com/getmilpa/app-runtime/issues/704)) ([13903c4](https://github.com/getmilpa/app-runtime/commit/13903c419e1aafd30d75eb7789a91c62206c3301))
* two comparisons PHPStan 2.3 proves constant in the agent run ([#707](https://github.com/getmilpa/app-runtime/issues/707)) ([5e0b99a](https://github.com/getmilpa/app-runtime/commit/5e0b99a0272cce92a56493d83a08f8d9df767581))

## [0.209.0](https://github.com/getmilpa/app-runtime/compare/v0.208.0...v0.209.0) (2026-10-06)


### Features

* rows are declared, and the house seeds them on promotion (greenhouse decisions/0574) ([#702](https://github.com/getmilpa/app-runtime/issues/702)) ([7c86ab5](https://github.com/getmilpa/app-runtime/commit/7c86ab56ecbc6f330ed12a59fb3502a220dfa4ec))

## [0.208.0](https://github.com/getmilpa/app-runtime/compare/v0.207.3...v0.208.0) (2026-10-05)


### Features

* a declared screen mounts at a route, and a seat declares screens (greenhouse decisions/0570) ([#696](https://github.com/getmilpa/app-runtime/issues/696)) ([5cdf655](https://github.com/getmilpa/app-runtime/commit/5cdf6558702bc213c6771c293397aab836d14862))


### Bug Fixes

* a repair hint names a call the house runs, and a yes is not spent on one it refuses ([#697](https://github.com/getmilpa/app-runtime/issues/697)) ([8813864](https://github.com/getmilpa/app-runtime/commit/88138646f3b668ec8342e8a909f9417313991189))

## [0.207.3](https://github.com/getmilpa/app-runtime/compare/v0.207.2...v0.207.3) (2026-10-05)


### Bug Fixes

* the house's secrets do not travel to the model ([#699](https://github.com/getmilpa/app-runtime/issues/699)) ([83d94a2](https://github.com/getmilpa/app-runtime/commit/83d94a2833f7cc57fe8ed32b7052174e19783045))

## [0.207.2](https://github.com/getmilpa/app-runtime/compare/v0.207.1...v0.207.2) (2026-10-04)


### Bug Fixes

* founding refuses a domain or an objective that says nothing (greenhouse decisions/0566) ([#694](https://github.com/getmilpa/app-runtime/issues/694)) ([c015a12](https://github.com/getmilpa/app-runtime/commit/c015a12928fa3548d575503924d46861a94adf70))

## [0.207.1](https://github.com/getmilpa/app-runtime/compare/v0.207.0...v0.207.1) (2026-10-03)


### Bug Fixes

* the house's closure verdict reaches the surface watching the session (greenhouse decisions/0563) ([#692](https://github.com/getmilpa/app-runtime/issues/692)) ([d40ef63](https://github.com/getmilpa/app-runtime/commit/d40ef635610940254ab0409ef8e7aa5483cb6d9d))

## [0.207.0](https://github.com/getmilpa/app-runtime/compare/v0.206.4...v0.207.0) (2026-10-03)


### Features

* a command the house hands a person carries the way to reach it ([#690](https://github.com/getmilpa/app-runtime/issues/690)) ([dbd6300](https://github.com/getmilpa/app-runtime/commit/dbd630073db304c78a53ca2262e8c0fced70336d))


### Bug Fixes

* a trial runs inside an unprivileged container (greenhouse decisions/0558) ([#689](https://github.com/getmilpa/app-runtime/issues/689)) ([2c04974](https://github.com/getmilpa/app-runtime/commit/2c049742c20d67f27ab5a7f691ad5c50a1d00bc6))

## [0.206.4](https://github.com/getmilpa/app-runtime/compare/v0.206.3...v0.206.4) (2026-10-02)


### Bug Fixes

* a scaffold's body is the scaffold's on any route (greenhouse decisions/0556) ([#687](https://github.com/getmilpa/app-runtime/issues/687)) ([a0b3a3a](https://github.com/getmilpa/app-runtime/commit/a0b3a3a5bded5bb9310c73db68abde6d8aae83cc))

## [0.206.3](https://github.com/getmilpa/app-runtime/compare/v0.206.2...v0.206.3) (2026-10-02)


### Bug Fixes

* a route the goal writes is the only one that closes (greenhouse decisions/0555) ([#685](https://github.com/getmilpa/app-runtime/issues/685)) ([62d75c1](https://github.com/getmilpa/app-runtime/commit/62d75c1b0aec6713bcd0f64d2cd41422ce839abf))

## [0.206.2](https://github.com/getmilpa/app-runtime/compare/v0.206.1...v0.206.2) (2026-10-02)


### Bug Fixes

* a route served by its scaffold is not the work (greenhouse decisions/0554) ([#683](https://github.com/getmilpa/app-runtime/issues/683)) ([0b78155](https://github.com/getmilpa/app-runtime/commit/0b78155fe1dc6e73d61b4eca503d9ca4a032e3ff))

## [0.206.1](https://github.com/getmilpa/app-runtime/compare/v0.206.0...v0.206.1) (2026-10-01)


### Bug Fixes

* --deny accepts a tool not offered yet (greenhouse decisions/0553) ([#681](https://github.com/getmilpa/app-runtime/issues/681)) ([890d835](https://github.com/getmilpa/app-runtime/commit/890d8352ee2a7d73bdacd8392af7c00dd304cc7f))

## [0.206.0](https://github.com/getmilpa/app-runtime/compare/v0.205.0...v0.206.0) (2026-10-01)


### Features

* a declared endpoint's 401 names MILPA_AGENT_API_KEY; tokens say they are opaque ([#678](https://github.com/getmilpa/app-runtime/issues/678)) ([6964af1](https://github.com/getmilpa/app-runtime/commit/6964af1495d43fb0471e3a87f40fdd1cce491e7a))
* **agent:** the resident observes a route on demand (route:observe) ([#677](https://github.com/getmilpa/app-runtime/issues/677)) ([a8cfc52](https://github.com/getmilpa/app-runtime/commit/a8cfc52d7d65aa4827159de1541404c975df95cb))


### Bug Fixes

* tool names meet the catalogue by identity, and auto asks for what no grant can admit (greenhouse decisions/0550) ([#679](https://github.com/getmilpa/app-runtime/issues/679)) ([443fe46](https://github.com/getmilpa/app-runtime/commit/443fe46973674eeeacabe4cb643844d5698b7d80))

## [0.205.0](https://github.com/getmilpa/app-runtime/compare/v0.204.1...v0.205.0) (2026-09-30)


### Features

* **agent:** an agent receipt covers answering its own session, never over MCP ([#675](https://github.com/getmilpa/app-runtime/issues/675)) ([48706c2](https://github.com/getmilpa/app-runtime/commit/48706c24b21165c5ebd234ccf9eac266b186661b))
* **auth:** MCP and the terminal judge an operation's permission with the host's resolver ([#674](https://github.com/getmilpa/app-runtime/issues/674)) ([5d86aed](https://github.com/getmilpa/app-runtime/commit/5d86aed3407e792afcf444c06e18e74acdf69e8a))

## [0.204.1](https://github.com/getmilpa/app-runtime/compare/v0.204.0...v0.204.1) (2026-09-30)


### Bug Fixes

* **authoring:** the boundary judges the permission of the operation that runs ([#672](https://github.com/getmilpa/app-runtime/issues/672)) ([2378eda](https://github.com/getmilpa/app-runtime/commit/2378edaea312b596139bf016fb7a2e9bc77c9ed9))

## [0.204.0](https://github.com/getmilpa/app-runtime/compare/v0.203.0...v0.204.0) (2026-09-30)


### Features

* **agent:** an AUTO leg takes its steps and its inherited window from the model's window ([#668](https://github.com/getmilpa/app-runtime/issues/668)) ([4b462da](https://github.com/getmilpa/app-runtime/commit/4b462dadd1a012c1bb09a0a23ee12d451d28465c))


### Bug Fixes

* **agent:** a route that fails carries the cause the house logged, in the receipt only ([#666](https://github.com/getmilpa/app-runtime/issues/666)) ([ba6c1db](https://github.com/getmilpa/app-runtime/commit/ba6c1dbe523580a08ae32ecbf450749aded44866))
* **agent:** a scope the panel grants says so and is never a house debt ([#670](https://github.com/getmilpa/app-runtime/issues/670)) ([9c995c4](https://github.com/getmilpa/app-runtime/commit/9c995c4518a9835a54b8c0b5da64f48fa8d90e50))
* **agent:** an undeclared model is the one the endpoint serves, and the banner stops naming a fallback ([#667](https://github.com/getmilpa/app-runtime/issues/667)) ([66a55ba](https://github.com/getmilpa/app-runtime/commit/66a55ba4cc0a95a5439c0d4256c017040c3ef3ca))
* **identity:** a name holds one seat — identity:seat and identity:accept refuse a second one ([#665](https://github.com/getmilpa/app-runtime/issues/665)) ([1f84714](https://github.com/getmilpa/app-runtime/commit/1f84714062668985b5fc5b45f2ed5eea4735ebdd))
* **trial:** a promotion that breaks a route of the house does not land ([#669](https://github.com/getmilpa/app-runtime/issues/669)) ([d5ce11f](https://github.com/getmilpa/app-runtime/commit/d5ce11fd3c73883b18a686224b4e8ee7e11d754b))

## [0.203.0](https://github.com/getmilpa/app-runtime/compare/v0.202.0...v0.203.0) (2026-09-30)


### Features

* **passkey:** the process that serves the house may name the origin it serves it on ([#663](https://github.com/getmilpa/app-runtime/issues/663)) ([22d1281](https://github.com/getmilpa/app-runtime/commit/22d12812f2dac9940e4bb6980d8a2ef56301f505))

## [0.202.0](https://github.com/getmilpa/app-runtime/compare/v0.201.0...v0.202.0) (2026-09-29)


### Features

* **agent:** a session the house verified answers a continue without a model call ([#654](https://github.com/getmilpa/app-runtime/issues/654)) ([c612f22](https://github.com/getmilpa/app-runtime/commit/c612f22a33d65d06b1dcd6227d8e7bc3130f5587))
* **witness:** composer boots a staged copy of the house before it lands ([#656](https://github.com/getmilpa/app-runtime/issues/656)) ([3016d21](https://github.com/getmilpa/app-runtime/commit/3016d2121693ee329c151a3121701e302b8a4f2a))


### Bug Fixes

* **agent:** a seat carries the plugin switch it made in its trial into the house ([#659](https://github.com/getmilpa/app-runtime/issues/659)) ([6f878c1](https://github.com/getmilpa/app-runtime/commit/6f878c17257195194f678bb9221fbd2046e73924))
* **agent:** a writer the house boots a copy for still boots it inside a leg's trial ([#657](https://github.com/getmilpa/app-runtime/issues/657)) ([59346ff](https://github.com/getmilpa/app-runtime/commit/59346ff8527b1937b2e774f982db4b039982ff41))
* **console:** coa chat, coa shell and coa mcp sign for nobody either ([#655](https://github.com/getmilpa/app-runtime/issues/655)) ([d977663](https://github.com/getmilpa/app-runtime/commit/d977663699135b927199594a7a02940d86774da5))
* **passkey:** a house from 0.200.x keeps booting on 0.201, held to the origins a new house gets written ([#662](https://github.com/getmilpa/app-runtime/issues/662)) ([6b96e5a](https://github.com/getmilpa/app-runtime/commit/6b96e5a6f12da5a5e8ab54ad7b5ce4d9c32caa85))

## [0.201.0](https://github.com/getmilpa/app-runtime/compare/v0.200.3...v0.201.0) (2026-09-29)


### ⚠ BREAKING CHANGES

* **passkey:** passkey.origins is required whenever passkey.rpId is declared; PasskeyController, PasskeyIntentController, PasskeyIntentProof and PasskeyIntentAdmission::admit take a RelyingParty where they took the rpId string; assertions and registrations without UV or from an unlisted origin are refused; milpa/auth < 0.11 conflicts. See README, Upgrading.

### Features

* **passkey:** every ceremony answers only to the house's declared origins and a verified user, and the ledgers are the container's ([#658](https://github.com/getmilpa/app-runtime/issues/658)) ([a877906](https://github.com/getmilpa/app-runtime/commit/a877906db53157d11bd49ddf14db2eb3b31ca379))

## [0.200.3](https://github.com/getmilpa/app-runtime/compare/v0.200.2...v0.200.3) (2026-09-29)


### Bug Fixes

* **agent:** a test run is not a change to the house, and the claim door reads the leg's closure ([#652](https://github.com/getmilpa/app-runtime/issues/652)) ([d1511fa](https://github.com/getmilpa/app-runtime/commit/d1511faf8ef9c17d9c7c8c9f97a50e431ecbe31a))

## [0.200.2](https://github.com/getmilpa/app-runtime/compare/v0.200.1...v0.200.2) (2026-09-29)


### Bug Fixes

* **agent:** a derived closure names the goal's subject, and an unsigned call makes no lasting change as the terminal ([#650](https://github.com/getmilpa/app-runtime/issues/650)) ([f099dfd](https://github.com/getmilpa/app-runtime/commit/f099dfd78b86349b00d4f6325a3c259bea2f544a))

## [0.200.1](https://github.com/getmilpa/app-runtime/compare/v0.200.0...v0.200.1) (2026-09-29)


### Bug Fixes

* **config:** config:set declares its value as any JSON value by name ([#648](https://github.com/getmilpa/app-runtime/issues/648)) ([779aec9](https://github.com/getmilpa/app-runtime/commit/779aec9a78359b30bf61431b51ab0bb5f3332189))
* **console:** the terminal comes back after every child, and Ctrl-C leaves a turn ([#647](https://github.com/getmilpa/app-runtime/issues/647)) ([2aed157](https://github.com/getmilpa/app-runtime/commit/2aed157049e9666ea4febe50025fd28c096988d1))

## [0.200.0](https://github.com/getmilpa/app-runtime/compare/v0.199.0...v0.200.0) (2026-09-29)


### Features

* **console:** coa chat and coa shell know when their kernel went stale ([#645](https://github.com/getmilpa/app-runtime/issues/645)) ([106a402](https://github.com/getmilpa/app-runtime/commit/106a4024d3cc40d896f67640461c2ead989bd319))


### Bug Fixes

* **agent:** the line check reads the session's opening, and the epilogue reads the final verdict ([#643](https://github.com/getmilpa/app-runtime/issues/643)) ([b085a94](https://github.com/getmilpa/app-runtime/commit/b085a94e9fce754bb920a66d72f97738f9d1db6c))
* **capabilities:** enable declares installed identity's relying party and wires what it requires ([#640](https://github.com/getmilpa/app-runtime/issues/640)) ([ee0bd14](https://github.com/getmilpa/app-runtime/commit/ee0bd14630880765beee9ce42af3f7fbdb80f57c))
* the consent wire answers yes/no; a recorded or posted sí still reads as yes ([#644](https://github.com/getmilpa/app-runtime/issues/644)) ([384581b](https://github.com/getmilpa/app-runtime/commit/384581ba0503fd0abfa640aff2128ac8c788b2ef))

## [0.199.0](https://github.com/getmilpa/app-runtime/compare/v0.198.0...v0.199.0) (2026-09-29)


### Features

* **boot:** every writer of the house's definition boots a copy first ([#638](https://github.com/getmilpa/app-runtime/issues/638)) ([72128a6](https://github.com/getmilpa/app-runtime/commit/72128a65ebae7786d381f86a4766095cdd8a395b))

## [0.198.0](https://github.com/getmilpa/app-runtime/compare/v0.197.0...v0.198.0) (2026-09-29)


### Features

* **agent:** a run holds its session's lease and records the window it obeys ([#636](https://github.com/getmilpa/app-runtime/issues/636)) ([45b2494](https://github.com/getmilpa/app-runtime/commit/45b2494e9f1ec5b3068c8fbc98785b85ecc81ba6))
* **promote:** boot the house as it would be before writing; a front controller's broken boot answers 503 ([#634](https://github.com/getmilpa/app-runtime/issues/634)) ([1fcb3af](https://github.com/getmilpa/app-runtime/commit/1fcb3af54f31f2c8cb08178c03aedd31ac745d9f))


### Bug Fixes

* **agent:** derive the output limit from the window; ask in English ([#637](https://github.com/getmilpa/app-runtime/issues/637)) ([1b6b2c6](https://github.com/getmilpa/app-runtime/commit/1b6b2c6e2dc8cba2b7a6a6eecc4cdcae0296972e))


### Performance Improvements

* **agent:** a leg reads its session once and runs with the memory the house declares ([#635](https://github.com/getmilpa/app-runtime/issues/635)) ([0431284](https://github.com/getmilpa/app-runtime/commit/0431284235d442b7dc6ca209030f43d074b3405d))

## [0.197.0](https://github.com/getmilpa/app-runtime/compare/v0.196.0...v0.197.0) (2026-09-29)


### Features

* a broken promotion never strands the house (greenhouse 0506) ([#632](https://github.com/getmilpa/app-runtime/issues/632)) ([31fde28](https://github.com/getmilpa/app-runtime/commit/31fde280d1d98469700c3502cea99990a8adb3a3))
* **closure:** the house closes work planned with todos; a claim reads its stream once; a dying leg says so ([#631](https://github.com/getmilpa/app-runtime/issues/631)) ([2085d06](https://github.com/getmilpa/app-runtime/commit/2085d065c47c7f37d86121360353899e573c3c3f))
* **console:** coa mcp and coa panel restart their kernel when the house changes ([#629](https://github.com/getmilpa/app-runtime/issues/629)) ([5b57cae](https://github.com/getmilpa/app-runtime/commit/5b57cae5a15cad4a4ac605a404108193decac056))


### Bug Fixes

* **frontier:** a grant says what it opens, and write over existing work is never one touch ([#630](https://github.com/getmilpa/app-runtime/issues/630)) ([112483e](https://github.com/getmilpa/app-runtime/commit/112483e76165fddbba971a212626b74dedd93efa))

## [0.196.0](https://github.com/getmilpa/app-runtime/compare/v0.195.0...v0.196.0) (2026-09-28)


### Features

* **serve:** coa serve answers with workers, so a long turn does not block the panel ([#627](https://github.com/getmilpa/app-runtime/issues/627)) ([00e8f5a](https://github.com/getmilpa/app-runtime/commit/00e8f5ae008865896f50cdbc8c6a1652cc6b8c38))
* **support:** a kernel knows when it went stale; children of the house find PHP under FrankenPHP ([#626](https://github.com/getmilpa/app-runtime/issues/626)) ([557e33b](https://github.com/getmilpa/app-runtime/commit/557e33b669c1700d1bff8e947056144f8e859c46))

## [0.195.0](https://github.com/getmilpa/app-runtime/compare/v0.194.0...v0.195.0) (2026-09-28)


### Features

* **agent:** one signature per sequence — legs and resumes cite the receipt ([#623](https://github.com/getmilpa/app-runtime/issues/623)) ([efa28a8](https://github.com/getmilpa/app-runtime/commit/efa28a8099ce43ab9ce8d121a6ca5da396f9b6d1))
* **identity:** the resident takes its seat by signing the invitation of whoever answers for it (greenhouse 0499) ([#624](https://github.com/getmilpa/app-runtime/issues/624)) ([76586ed](https://github.com/getmilpa/app-runtime/commit/76586ed3fd002e3e495d708373cbbc27f2ce3824))


### Bug Fixes

* **agent:** a short name names its qualified class in the intent contract (greenhouse 0501) ([#622](https://github.com/getmilpa/app-runtime/issues/622)) ([dd6e26b](https://github.com/getmilpa/app-runtime/commit/dd6e26bc93ccc8bcb631f64f564abe298c4afe7e))

## [0.194.0](https://github.com/getmilpa/app-runtime/compare/v0.193.0...v0.194.0) (2026-09-28)


### Features

* **identity:** only the seat's line sets its goal, mode or next turn; agent:model declares its scope (greenhouse 0497) ([#619](https://github.com/getmilpa/app-runtime/issues/619)) ([4041682](https://github.com/getmilpa/app-runtime/commit/40416823259a598fed53e7e10a0e0ed45292820a))
* **identity:** the first passkey enters with the invitation of whoever opened the panel (greenhouse 0498) ([#620](https://github.com/getmilpa/app-runtime/issues/620)) ([e5440bf](https://github.com/getmilpa/app-runtime/commit/e5440bfbf031a2ac5fcf76ae7689ac8f85699dea))


### Bug Fixes

* **frontier:** offer a grant only for a real or a named plugin ([#618](https://github.com/getmilpa/app-runtime/issues/618)) ([46501a1](https://github.com/getmilpa/app-runtime/commit/46501a1b9314611d67f009c6aab03b2e9582b743))

## [0.193.0](https://github.com/getmilpa/app-runtime/compare/v0.192.0...v0.193.0) (2026-09-28)


### Features

* **identity:** only the seat's line answers its session; a grant tells the session (greenhouse 0495) ([#616](https://github.com/getmilpa/app-runtime/issues/616)) ([2ec0bfd](https://github.com/getmilpa/app-runtime/commit/2ec0bfd9072b43d5a40b894795cec79eb337a8ed))

## [0.192.0](https://github.com/getmilpa/app-runtime/compare/v0.191.0...v0.192.0) (2026-09-28)


### Features

* **agent:** the house observes the route a promotion landed (greenhouse 0494) ([#613](https://github.com/getmilpa/app-runtime/issues/613)) ([4115ff0](https://github.com/getmilpa/app-runtime/commit/4115ff0ad557b218a77c890cd43f2501b2cd8a79))
* **identity:** the human who enrolled a seat grants the scope its refusal names ([#614](https://github.com/getmilpa/app-runtime/issues/614)) ([620ce75](https://github.com/getmilpa/app-runtime/commit/620ce75c16c0628287a45b86ad214967c164415b))

## [0.191.0](https://github.com/getmilpa/app-runtime/compare/v0.190.0...v0.191.0) (2026-09-27)


### Features

* **agent:** an exhausted epilogue records the closure verdict ([#611](https://github.com/getmilpa/app-runtime/issues/611)) ([f88e95e](https://github.com/getmilpa/app-runtime/commit/f88e95ea491433c9015178848d993824f8e350f5))

## [0.190.0](https://github.com/getmilpa/app-runtime/compare/v0.189.0...v0.190.0) (2026-09-27)


### Features

* **agent:** the house derives closure for sessions without todos ([#609](https://github.com/getmilpa/app-runtime/issues/609)) ([993b97c](https://github.com/getmilpa/app-runtime/commit/993b97cc64cd7aa58ffa802e43d6f2045790776f))

## [0.189.0](https://github.com/getmilpa/app-runtime/compare/v0.188.2...v0.189.0) (2026-09-27)


### Features

* **agent:** the constitution reaches the agent ([#607](https://github.com/getmilpa/app-runtime/issues/607)) ([22138cd](https://github.com/getmilpa/app-runtime/commit/22138cdc372302cd995ed945eeab633e94f800aa))

## [0.188.2](https://github.com/getmilpa/app-runtime/compare/v0.188.1...v0.188.2) (2026-09-27)


### Bug Fixes

* **agent:** the refusal teaches the reference ([#605](https://github.com/getmilpa/app-runtime/issues/605)) ([869e7b8](https://github.com/getmilpa/app-runtime/commit/869e7b8f6021da5fbe33fb8c546774878209aaf2))

## [0.188.1](https://github.com/getmilpa/app-runtime/compare/v0.188.0...v0.188.1) (2026-09-26)


### Bug Fixes

* **web:** a lent reading says its audience ([#603](https://github.com/getmilpa/app-runtime/issues/603)) ([3217d37](https://github.com/getmilpa/app-runtime/commit/3217d37189f59c78063d39cb62903cbac6722648))

## [0.188.0](https://github.com/getmilpa/app-runtime/compare/v0.187.2...v0.188.0) (2026-09-26)


### Features

* **web:** a reading the house lends ([#601](https://github.com/getmilpa/app-runtime/issues/601)) ([699b730](https://github.com/getmilpa/app-runtime/commit/699b730d7bfaa4f4e1a7761c828e62935d224342))

## [0.187.2](https://github.com/getmilpa/app-runtime/compare/v0.187.1...v0.187.2) (2026-09-26)


### Bug Fixes

* **framework:** what is taken stays written ([#599](https://github.com/getmilpa/app-runtime/issues/599)) ([881bfbc](https://github.com/getmilpa/app-runtime/commit/881bfbcbd205fe9a77f78f0f6782d96b26cf0800))

## [0.187.1](https://github.com/getmilpa/app-runtime/compare/v0.187.0...v0.187.1) (2026-09-26)


### Bug Fixes

* **screens:** children obey the contract their root obeys ([#597](https://github.com/getmilpa/app-runtime/issues/597)) ([8fd5479](https://github.com/getmilpa/app-runtime/commit/8fd547919c49d19e7ac23aafad5e3e8c24009c2d))

## [0.187.0](https://github.com/getmilpa/app-runtime/compare/v0.186.0...v0.187.0) (2026-09-26)


### Features

* **screens:** a number read live ([#595](https://github.com/getmilpa/app-runtime/issues/595)) ([d795333](https://github.com/getmilpa/app-runtime/commit/d7953330dab6a4361cdd5b42c0d4440efbed13eb))

## [0.186.0](https://github.com/getmilpa/app-runtime/compare/v0.185.6...v0.186.0) (2026-09-26)


### Features

* **agent:** the epilogue ([#593](https://github.com/getmilpa/app-runtime/issues/593)) ([1b17fcd](https://github.com/getmilpa/app-runtime/commit/1b17fcda258ddadab9787bb902c5a1854b663fc6))

## [0.185.6](https://github.com/getmilpa/app-runtime/compare/v0.185.5...v0.185.6) (2026-09-26)


### Bug Fixes

* **agent:** finishing is a way out ([#591](https://github.com/getmilpa/app-runtime/issues/591)) ([1e6dd99](https://github.com/getmilpa/app-runtime/commit/1e6dd993ff4692abc46704a9dfcce1819eb0b0a1))

## [0.185.5](https://github.com/getmilpa/app-runtime/compare/v0.185.4...v0.185.5) (2026-09-26)


### Bug Fixes

* **agent:** the house's voice is not an answer ([#588](https://github.com/getmilpa/app-runtime/issues/588)) ([5f3b1d3](https://github.com/getmilpa/app-runtime/commit/5f3b1d33c6956d77e1d04edc845c1a0abad3f493))

## [0.185.4](https://github.com/getmilpa/app-runtime/compare/v0.185.3...v0.185.4) (2026-09-25)


### Bug Fixes

* **agent:** the house asks the question the model put in prose ([#586](https://github.com/getmilpa/app-runtime/issues/586)) ([add7635](https://github.com/getmilpa/app-runtime/commit/add76356d29d8dc48c5751382238fa5e8acd0050))

## [0.185.3](https://github.com/getmilpa/app-runtime/compare/v0.185.2...v0.185.3) (2026-09-25)


### Bug Fixes

* **entities:** one entity name, every door ([#584](https://github.com/getmilpa/app-runtime/issues/584)) ([71cf28a](https://github.com/getmilpa/app-runtime/commit/71cf28a42e41e7a98cbf393ee9346b71bdd37741))

## [0.185.2](https://github.com/getmilpa/app-runtime/compare/v0.185.1...v0.185.2) (2026-09-25)


### Bug Fixes

* **screens:** an entity is named without backslashes ([#582](https://github.com/getmilpa/app-runtime/issues/582)) ([a0c5e45](https://github.com/getmilpa/app-runtime/commit/a0c5e4539798594c6328aec370e8e3f8ea1ba1b9))

## [0.185.1](https://github.com/getmilpa/app-runtime/compare/v0.185.0...v0.185.1) (2026-09-25)


### Bug Fixes

* **components:** a word does not promise what its root cannot receive ([#580](https://github.com/getmilpa/app-runtime/issues/580)) ([c8896b0](https://github.com/getmilpa/app-runtime/commit/c8896b037ad3fe150b41a8a174c694e11cf4bfa9))

## [0.185.0](https://github.com/getmilpa/app-runtime/compare/v0.184.2...v0.185.0) (2026-09-25)


### Features

* **agent:** acceptance follows the promotion ([#578](https://github.com/getmilpa/app-runtime/issues/578)) ([91375a5](https://github.com/getmilpa/app-runtime/commit/91375a58f07ec2ebf03ccc66e26f960b315a20e3))

## [0.184.2](https://github.com/getmilpa/app-runtime/compare/v0.184.1...v0.184.2) (2026-09-25)


### Bug Fixes

* **components:** a word binds where its root can ([#576](https://github.com/getmilpa/app-runtime/issues/576)) ([a5545f7](https://github.com/getmilpa/app-runtime/commit/a5545f7ee4c89be37bc3cfe15da205c1fe927fde))

## [0.184.1](https://github.com/getmilpa/app-runtime/compare/v0.184.0...v0.184.1) (2026-09-25)


### Bug Fixes

* **trials:** a refusal in a trial reaches the agent with its reason ([#574](https://github.com/getmilpa/app-runtime/issues/574)) ([0949711](https://github.com/getmilpa/app-runtime/commit/0949711553d57a92e7ae360ca5cc7e10a78e7c37))

## [0.184.0](https://github.com/getmilpa/app-runtime/compare/v0.183.1...v0.184.0) (2026-09-25)


### Features

* **trials:** no merge of what actually collides ([#572](https://github.com/getmilpa/app-runtime/issues/572)) ([90275ea](https://github.com/getmilpa/app-runtime/commit/90275ea05644724bab8cc99d5fabac34e9af2306))

## [0.183.1](https://github.com/getmilpa/app-runtime/compare/v0.183.0...v0.183.1) (2026-09-24)


### Bug Fixes

* **agent:** remember interruptions, observe the house, name the verb ([#570](https://github.com/getmilpa/app-runtime/issues/570)) ([cb0482c](https://github.com/getmilpa/app-runtime/commit/cb0482c9038df45213f9ef800cd59b380353914f))

## [0.183.0](https://github.com/getmilpa/app-runtime/compare/v0.182.0...v0.183.0) (2026-09-24)


### Features

* **components:** a house learns a word ([#568](https://github.com/getmilpa/app-runtime/issues/568)) ([7c0853c](https://github.com/getmilpa/app-runtime/commit/7c0853c2a1ee0755a269ef7662a9d8674e987a93))

## [0.182.0](https://github.com/getmilpa/app-runtime/compare/v0.181.0...v0.182.0) (2026-09-24)


### Features

* **screens:** content binds to public entities, and a type binds by its contract ([#566](https://github.com/getmilpa/app-runtime/issues/566)) ([7e838cb](https://github.com/getmilpa/app-runtime/commit/7e838cb20059daffb372a5d5d1e0fdb5cb2a73c3))

## [0.181.0](https://github.com/getmilpa/app-runtime/compare/v0.180.0...v0.181.0) (2026-09-24)


### Features

* **screens:** a rehearsed screen is promoted like any other work ([#564](https://github.com/getmilpa/app-runtime/issues/564)) ([624e544](https://github.com/getmilpa/app-runtime/commit/624e5446b77134dc8a5ff96cd4600013595c15aa))

## [0.180.0](https://github.com/getmilpa/app-runtime/compare/v0.179.5...v0.180.0) (2026-09-24)


### Features

* **screens:** a declared data-table may bind to an entity that is already public ([#562](https://github.com/getmilpa/app-runtime/issues/562)) ([bda0381](https://github.com/getmilpa/app-runtime/commit/bda0381650561bdcbcc39a0976ab7a00d08f3dab))

## [0.179.5](https://github.com/getmilpa/app-runtime/compare/v0.179.4...v0.179.5) (2026-09-24)


### Bug Fixes

* promote plugin configuration, and keep runtime outcomes out of the model's voice ([#560](https://github.com/getmilpa/app-runtime/issues/560)) ([9ab43f1](https://github.com/getmilpa/app-runtime/commit/9ab43f1c32fcd81cfc0c816532052dbf5baf03b8))

## [0.179.4](https://github.com/getmilpa/app-runtime/compare/v0.179.3...v0.179.4) (2026-09-24)


### Bug Fixes

* **capabilities:** enabling what is installed declares what it lacks ([#557](https://github.com/getmilpa/app-runtime/issues/557)) ([c306a42](https://github.com/getmilpa/app-runtime/commit/c306a4293dc07da362837a4e71cea7cc65312614))
* **screens:** a served receipt is earned, and an unmounted wire names its fix ([#558](https://github.com/getmilpa/app-runtime/issues/558)) ([8af711c](https://github.com/getmilpa/app-runtime/commit/8af711c71c529132162e3044d150f15b4a3f6914))

## [0.179.3](https://github.com/getmilpa/app-runtime/compare/v0.179.2...v0.179.3) (2026-09-24)


### Bug Fixes

* **live:** an app without milpa/auth has an anonymous caller, not a 500 ([#555](https://github.com/getmilpa/app-runtime/issues/555)) ([4e03306](https://github.com/getmilpa/app-runtime/commit/4e03306b4267ca4912b5437d648366003d395952))

## [0.179.2](https://github.com/getmilpa/app-runtime/compare/v0.179.1...v0.179.2) (2026-09-24)


### Bug Fixes

* **recipe:** a finished recipe says what its steps left for a human ([#553](https://github.com/getmilpa/app-runtime/issues/553)) ([3ce99ec](https://github.com/getmilpa/app-runtime/commit/3ce99ec9e059b61dfeeb69cca87cfe095362233c))

## [0.179.1](https://github.com/getmilpa/app-runtime/compare/v0.179.0...v0.179.1) (2026-09-23)


### Bug Fixes

* **dx:** asking what a recipe would do no longer costs a signature ([#551](https://github.com/getmilpa/app-runtime/issues/551)) ([35e3f78](https://github.com/getmilpa/app-runtime/commit/35e3f784a428d68532263e08aba9ab87d1fe6c9b))

## [0.179.0](https://github.com/getmilpa/app-runtime/compare/v0.178.4...v0.179.0) (2026-09-23)


### Features

* **agent:** govern staging resets ([#549](https://github.com/getmilpa/app-runtime/issues/549)) ([1d30641](https://github.com/getmilpa/app-runtime/commit/1d306410fcd041f598b6e8546ca6af503fb5c3ed))

## [0.178.4](https://github.com/getmilpa/app-runtime/compare/v0.178.3...v0.178.4) (2026-09-23)


### Bug Fixes

* **agent:** retain fresh pending promotion ([cf924df](https://github.com/getmilpa/app-runtime/commit/cf924df007634b07d1a6619769218d99e852fd33))
* **agent:** retain fresh pending promotion ([61e09eb](https://github.com/getmilpa/app-runtime/commit/61e09eba2f8bf35f2cfe80b41f7c3756f1019e50))

## [0.178.3](https://github.com/getmilpa/app-runtime/compare/v0.178.2...v0.178.3) (2026-09-23)


### Bug Fixes

* **agent:** resume pending multipart promotion ([d0d2fbb](https://github.com/getmilpa/app-runtime/commit/d0d2fbbcd003485428cbf8fc8e157987fbe4a3ab))
* **agent:** resume pending multipart promotion ([00174f0](https://github.com/getmilpa/app-runtime/commit/00174f060ffa30e1377c2d27737f797bbf731141))

## [0.178.2](https://github.com/getmilpa/app-runtime/compare/v0.178.1...v0.178.2) (2026-09-23)


### Bug Fixes

* **agent:** point rejected proposals to recorded edit ([bcfdf20](https://github.com/getmilpa/app-runtime/commit/bcfdf20307b0282e9ad8172b87e15dd835b68142))
* **agent:** point rejected proposals to recorded edit ([ff36b47](https://github.com/getmilpa/app-runtime/commit/ff36b472c4df7e3d9b5dc816ba0209a108cdd928))

## [0.178.1](https://github.com/getmilpa/app-runtime/compare/v0.178.0...v0.178.1) (2026-09-23)


### Bug Fixes

* **agent:** surface bounded trial failure summaries ([563277b](https://github.com/getmilpa/app-runtime/commit/563277b996f090b5017d36f2999ff1f73fb8cb82))
* **agent:** surface bounded trial failure summaries ([eb606c6](https://github.com/getmilpa/app-runtime/commit/eb606c604562ef2f85d48922a5e324a43e2bcb2e))

## [0.178.0](https://github.com/getmilpa/app-runtime/compare/v0.177.0...v0.178.0) (2026-09-23)


### Features

* configure local chat template thinking ([51e7b2e](https://github.com/getmilpa/app-runtime/commit/51e7b2e21f2eb77f39971effe01d3f8981a9150f))

## [0.177.0](https://github.com/getmilpa/app-runtime/compare/v0.176.0...v0.177.0) (2026-09-23)


### Features

* expose maximum Ollama reasoning effort ([b7513f1](https://github.com/getmilpa/app-runtime/commit/b7513f17e7f236257730c84c3b2c6eb412793e24))


### Bug Fixes

* keep live presentation stable across actions ([a72e88e](https://github.com/getmilpa/app-runtime/commit/a72e88e30e02988bdc3d17dbb0a3d3fdd370c993))
* stop recorded result reader recursion ([43679e5](https://github.com/getmilpa/app-runtime/commit/43679e5cc6a4ce8bbc2ace6f12d171397b7dc588))

## [0.176.0](https://github.com/getmilpa/app-runtime/compare/v0.175.13...v0.176.0) (2026-09-22)


### Features

* **agent:** configure Ollama reasoning effort ([91f922d](https://github.com/getmilpa/app-runtime/commit/91f922d293b1f9fe4edd0b9442ec4247991eabb3))
* **agent:** configure Ollama reasoning effort ([95641f8](https://github.com/getmilpa/app-runtime/commit/95641f8cdcd3b091ee81d351384e13308863827c))

## [0.175.13](https://github.com/getmilpa/app-runtime/compare/v0.175.12...v0.175.13) (2026-09-22)


### Bug Fixes

* **agent:** advertise pending multipart promotion exactly ([d44d25c](https://github.com/getmilpa/app-runtime/commit/d44d25ccbcd2ea75d706366eec5a18b164bff3eb))
* **agent:** advertise pending multipart promotion exactly ([ca5b01d](https://github.com/getmilpa/app-runtime/commit/ca5b01d9a3d3d53bc1b9102ccac31be2797510a2))

## [0.175.12](https://github.com/getmilpa/app-runtime/compare/v0.175.11...v0.175.12) (2026-09-22)


### Bug Fixes

* **agent:** keep final answer incomplete while first tool is pending ([#530](https://github.com/getmilpa/app-runtime/issues/530)) ([18f000b](https://github.com/getmilpa/app-runtime/commit/18f000be7f63d88ecddbb75cdd85529e3e36f218))

## [0.175.11](https://github.com/getmilpa/app-runtime/compare/v0.175.10...v0.175.11) (2026-09-22)


### Bug Fixes

* bind assembly retries to observed file inputs ([#528](https://github.com/getmilpa/app-runtime/issues/528)) ([cfd8579](https://github.com/getmilpa/app-runtime/commit/cfd8579693813b23356ad9742b0c9fe3a4252bca))

## [0.175.10](https://github.com/getmilpa/app-runtime/compare/v0.175.9...v0.175.10) (2026-09-22)


### Bug Fixes

* clarify case-sensitive plugin permission mismatches ([#526](https://github.com/getmilpa/app-runtime/issues/526)) ([2bcfc17](https://github.com/getmilpa/app-runtime/commit/2bcfc1797bd3eaf518b8fc1e4ff470667bfa3edf))

## [0.175.9](https://github.com/getmilpa/app-runtime/compare/v0.175.8...v0.175.9) (2026-09-22)


### Bug Fixes

* clarify promotion before continuing a trial part ([d0f71cd](https://github.com/getmilpa/app-runtime/commit/d0f71cdbc854d91f11c712961e4b27c870654a3f))
* clarify promotion before continuing a trial part ([f6b5a0b](https://github.com/getmilpa/app-runtime/commit/f6b5a0b1e1ee2684279afe2afe9edf6335a2e7e6))

## [0.175.8](https://github.com/getmilpa/app-runtime/compare/v0.175.7...v0.175.8) (2026-09-21)


### Bug Fixes

* Return refusals for reads hidden by progress recovery through the existing correction channel, without executing or restoring the read. Record each rejected attempt once, preserving identical-failure limits and recovery budgets. Earlier prerequisite, contract, intent and sterile-loop refusals retain their classification; scope and explicit-withdrawal behavior remain unchanged. Measured in Greenhouse decision 0451 and evidence 0900 ([4c87120](https://github.com/getmilpa/app-runtime/commit/4c8712041f73627403fba49346dc7e481491f437)).

## [0.175.7](https://github.com/getmilpa/app-runtime/compare/v0.175.6...v0.175.7) (2026-09-21)


### Bug Fixes

* Expose bounded native references for results recorded during the current agent invocation, composing with skill instructions before context budgeting. References identify stored bytes and preserve scope checks, storage status and progress recovery; they do not authorize reads or prove repair. Requires a gateway supporting `setSystemPromptProjection` (ai-gateway 0.33+). ([#519](https://github.com/getmilpa/app-runtime/pull/519))

## [0.175.6](https://github.com/getmilpa/app-runtime/compare/v0.175.5...v0.175.6) (2026-09-21)


### Bug Fixes

* Preserve access to arguments already recorded in the current session during progress recovery through the declared reader contract. Scopes, withdrawals, argument and cursor validation still apply; reading does not clear recovery. ([#517](https://github.com/getmilpa/app-runtime/pull/517))

## [0.175.5](https://github.com/getmilpa/app-runtime/compare/v0.175.4...v0.175.5) (2026-09-21)


### Bug Fixes

Preserve the optional gateway compatibility check while allowing static analysis with both ai-gateway 0.32.0 and 0.33.0. Runtime PHP is unchanged. With ai-gateway 0.33.0, skill-loading instructions follow each outgoing executable tool offer; update both packages for this behavior. The previous v0.175.4 release remains a draft after its tagged CI failed; its tag is unchanged.

* retain optional gateway detection across analysis vendors ([ce0d9cd](https://github.com/getmilpa/app-runtime/commit/ce0d9cd21811caa09a9c0c980bacb5869ef749bd))
* retain optional gateway detection across analysis vendors ([b6bd45b](https://github.com/getmilpa/app-runtime/commit/b6bd45bb8d55456f9af583cc2632eda977fa685c))

## [0.175.4](https://github.com/getmilpa/app-runtime/compare/v0.175.3...v0.175.4) (2026-09-21)


### Bug Fixes

With ai-gateway 0.33.0 or later, the default agent removes and restores its captured skill-loading section as `skill_load` leaves or returns to the executable offer. The initial session snapshot, history and permissions are preserved. Older gateways retain the initial-offer behavior; update both packages to receive the within-invocation correction.

* refresh skill instructions within an invocation (Greenhouse 0867) ([9ffb384](https://github.com/getmilpa/app-runtime/commit/9ffb3842c9523d4ba67bb20d1c075f24d377ea90))

## [0.175.3](https://github.com/getmilpa/app-runtime/compare/v0.175.2...v0.175.3) (2026-09-21)


### Bug Fixes

* align skill instructions with the governed tool offer ([9687181](https://github.com/getmilpa/app-runtime/commit/96871811992fcb3d0dda2cbeedbc8c7ffb79828a))

## [0.175.2](https://github.com/getmilpa/app-runtime/compare/v0.175.1...v0.175.2) (2026-09-21)


### Bug Fixes

* expose native invocation state to resumed agents ([a7974dd](https://github.com/getmilpa/app-runtime/commit/a7974dd6a3eb6946fb8e8b7fd55dd77b579f100e))

## [0.175.1](https://github.com/getmilpa/app-runtime/compare/v0.175.0...v0.175.1) (2026-09-21)


### Bug Fixes

* retain own recorded-result access during recovery ([1b166f8](https://github.com/getmilpa/app-runtime/commit/1b166f86b15ad401ba700bae7165801f425e7272))
* retain own recorded-result access during recovery ([4cf629f](https://github.com/getmilpa/app-runtime/commit/4cf629fa02e36bae0b6e7bf08719feffc20f3196))

## [0.175.0](https://github.com/getmilpa/app-runtime/compare/v0.174.0...v0.175.0) (2026-09-21)


### Features

* bound discovery and preserve resident execution contracts ([2a4beac](https://github.com/getmilpa/app-runtime/commit/2a4beacdd8efae2fa3421eca0a76a17c383a5a03))

## [0.174.0](https://github.com/getmilpa/app-runtime/compare/v0.173.0...v0.174.0) (2026-09-20)


### Features

* repair recorded proposals through confined authoring trials ([#500](https://github.com/getmilpa/app-runtime/issues/500); Greenhouse 0819) ([daaa9c7](https://github.com/getmilpa/app-runtime/commit/daaa9c79d25865c72fd575691cc4dc331ed26bb9))

## [0.173.0](https://github.com/getmilpa/app-runtime/compare/v0.172.0...v0.173.0) (2026-09-20)

### Features

* Recover from attributed syntax rejections ([#497](https://github.com/getmilpa/app-runtime/pull/497)).

The native authoring consumer recognizes DevTools 0.33 syntax receipts with preserved targets,
independently reproduces their parser findings and binds them to the admitted proposal. Repeated
findings, shifted locations and inline/finish transport cannot renew progress; different findings
or observed context remain distinct. Existing read permissions and progress limits still apply,
and failed authoring remains failed and unapplied. DevTools remains optional; older producers
retain their prior behavior without syntax diagnostic credit.

Measured with recovery and authority counterfactuals and the complete ToDo control in Greenhouse
evidence 0813 and decision 0438: https://github.com/getmilpa/greenhouse/pull/178.

## [0.172.0](https://github.com/getmilpa/app-runtime/compare/v0.171.0...v0.172.0) (2026-09-20)

### Features

* recover stored tool results with `agent:result` ([#494](https://github.com/getmilpa/app-runtime/pull/494))
  Read complete JSON pages by session and event sequence without executing the original tool again.
  Pages respect the transport budget and UTF-8 boundaries; cursors bind the result and recorded event while surviving journal growth.
  Read success remains separate from the original outcome and from complete, partial or unknown storage.
  Existing session-read scopes and progress limits still apply. Native evidence: [Greenhouse 0809](https://github.com/getmilpa/greenhouse/pull/174).

## [0.171.0](https://github.com/getmilpa/app-runtime/compare/v0.170.0...v0.171.0) (2026-09-20)


### Features

* recover reads from attributed static diagnostic findings ([#492](https://github.com/getmilpa/app-runtime/issues/492)) ([3e30a6a](https://github.com/getmilpa/app-runtime/commit/3e30a6a3226ceb2d294b15137909c3c1d14ae61b))
  A verified static rejection can restore recovery reads without counting as an applied change or positive evidence.
  Body hashes establish attribution; message/identifier findings distinguish new diagnostics from repeats and comment-only edits.
  Inline and staged submissions share that identity, read permissions still apply, and behavioral receipts retain their existing contract.
  Requires the optional `milpa/devtools` 0.32 producer for static receipts. Native evidence: [Greenhouse 0786](https://github.com/getmilpa/greenhouse/pull/152).

## [0.170.0](https://github.com/getmilpa/app-runtime/compare/v0.169.1...v0.170.0) (2026-09-17)


### Features

* expose bounded reads of recorded tool arguments ([5d6fcd8](https://github.com/getmilpa/app-runtime/commit/5d6fcd8c7cd692482e0b5527d2dc53de75b5b4b9))
  Recover a rejected proposal from its recorded argument as complete JSON pages. Continuation survives journal growth, respects the existing session read scopes and transport budget, and does not treat the recovered code as accepted or applied.

## [0.169.1](https://github.com/getmilpa/app-runtime/compare/v0.169.0...v0.169.1) (2026-09-17)


### Bug Fixes

* Credit native agent screen drafts by their persisted proposal values, so saving another revision of the same name, baseline, definition and build no longer renews progress recovery. Existing revisions, review links, scopes and historical events retain their behavior ([#488](https://github.com/getmilpa/app-runtime/pull/488)).

The observation applies to the agent registry with trials enabled. It does not certify UI behavior or authorize activation. Greenhouse evidence 0777 and decision 0432 retain the published baseline, verify 70 offline wire/intake pairs and preserve the complete composition control at 9 tests / 187 assertions. Package validation passed 1,903 tests / 8,464 assertions with 95.29% coverage, including PHP 8.3 and 8.4 CI on the reviewed source.

## [0.169.0](https://github.com/getmilpa/app-runtime/compare/v0.168.1...v0.169.0) (2026-09-17)


### Features

* recognize attributable authoring diagnostics in progress recovery ([b8ffcaa](https://github.com/getmilpa/app-runtime/commit/b8ffcaa6dd5943e575a619c05cbd463071ff53f8))

With devtools 0.31.0, the runtime binds a rejected implementation's behavioral receipt to
its admitted proposal, copied inputs and rollback. A new diagnostic restores permitted reads;
repeating the same judged body and inputs does not renew progress. Failed authoring stays
unapplied and contributes no positive verification. Existing explicit-test diagnostics,
authority checks and recovery windows remain unchanged. Measured in Greenhouse decision 0431
and evidence 0774: https://github.com/getmilpa/greenhouse/pull/140.

## [0.168.1](https://github.com/getmilpa/app-runtime/compare/v0.168.0...v0.168.1) (2026-09-17)


### Bug Fixes

* return known draft target mismatches as correctable argument errors ([8f44732](https://github.com/getmilpa/app-runtime/commit/8f44732df2c4f4ec2c14f19235bdaf41f3fe1178))

## [0.168.0](https://github.com/getmilpa/app-runtime/compare/v0.167.0...v0.168.0) (2026-09-17)


### Features

* integrate durable progress checkpoints for context pauses ([#482](https://github.com/getmilpa/app-runtime/issues/482)) ([f03cbf4](https://github.com/getmilpa/app-runtime/commit/f03cbf426e8742c0c7b8c4dc6584f2c410d65da8))
* retain progress windows across context budget pauses ([6bbcf5a](https://github.com/getmilpa/app-runtime/commit/6bbcf5adfce492766fb3a12c46212ee538d11ba2))

## [0.167.0](https://github.com/getmilpa/app-runtime/compare/v0.166.1...v0.167.0) (2026-09-17)


### Features

* bind explicit composition members to current delivery evidence ([8c1f9b1](https://github.com/getmilpa/app-runtime/commit/8c1f9b1886b0bc6b26b728e8e5ae0238312252e1))

## [0.166.1](https://github.com/getmilpa/app-runtime/compare/v0.166.0...v0.166.1) (2026-09-17)


### Bug Fixes

* recognize verified multipart finish candidates ([ca82d54](https://github.com/getmilpa/app-runtime/commit/ca82d54887171e4f7340df7c6ed4fd4054d8375a))

## [0.166.0](https://github.com/getmilpa/app-runtime/compare/v0.165.0...v0.166.0) (2026-09-17)


### Features

* declare native output capacity through app configuration ([14bc8b3](https://github.com/getmilpa/app-runtime/commit/14bc8b37f0e6272eb840a2c37bf703f203d30b63))

## [0.165.0](https://github.com/getmilpa/app-runtime/compare/v0.164.1...v0.165.0) (2026-09-17)


### Features

* recognize fresh failing-test diagnostics during recovery ([0fc8763](https://github.com/getmilpa/app-runtime/commit/0fc8763cb6b98322947b7a1c8e023885afa06fdb))

## [0.164.1](https://github.com/getmilpa/app-runtime/compare/v0.164.0...v0.164.1) (2026-09-17)


### Bug Fixes

* retain the caller-declared screen target on resume ([812cdec](https://github.com/getmilpa/app-runtime/commit/812cdecb3ca30b9c7658c4aec6a122ef028e0d14))

## [0.164.0](https://github.com/getmilpa/app-runtime/compare/v0.163.0...v0.164.0) (2026-09-17)


### Features

* declare immutable structured diagnostic output (greenhouse 0421) ([f07698b](https://github.com/getmilpa/app-runtime/commit/f07698b7562f8815fe7966d12d965ac6b020ec9f))

## [0.163.0](https://github.com/getmilpa/app-runtime/compare/v0.162.1...v0.163.0) (2026-09-16)


### Features

* deliver native read-only diagnostics against immutable criteria (greenhouse 0418/0736) ([975ae71](https://github.com/getmilpa/app-runtime/commit/975ae710b19bf1e0a9005be1c8ad1aaf58d6192d))

## [0.162.1](https://github.com/getmilpa/app-runtime/compare/v0.162.0...v0.162.1) (2026-09-16)


### Bug Fixes

* include durable delivery facts in resident context ([#466](https://github.com/getmilpa/app-runtime/issues/466)) ([79885df](https://github.com/getmilpa/app-runtime/commit/79885df7273422f48ac71dbfa910a1f2dcc197f1))

## [0.162.0](https://github.com/getmilpa/app-runtime/compare/v0.161.1...v0.162.0) (2026-09-15)


### Features

* bind delivery candidates to prior expectations ([9a66fa6](https://github.com/getmilpa/app-runtime/commit/9a66fa6446ed340a593e50e3930eb0fe4afcb8c3))
* bind native delivery candidates to prior expectations ([5c63285](https://github.com/getmilpa/app-runtime/commit/5c63285e27825a86b89afec1941b42dadd397734))

## [0.161.1](https://github.com/getmilpa/app-runtime/compare/v0.161.0...v0.161.1) (2026-09-15)


### Bug Fixes

* **agent:** preserve launch schema and resumed operator withdrawals ([cd07186](https://github.com/getmilpa/app-runtime/commit/cd0718621259f61c5fac770b2c7353604a46ff53))

## [0.161.0](https://github.com/getmilpa/app-runtime/compare/v0.160.2...v0.161.0) (2026-09-15)


### Features

* derive declared delivery closure after a proven final answer ([d1cc016](https://github.com/getmilpa/app-runtime/commit/d1cc016b9dd0075fa5c5837fa3a10f4fa8653bfd))
* derive declared delivery closure after a proven final answer ([ed63131](https://github.com/getmilpa/app-runtime/commit/ed6313116d383325935336ac9c1aab47502d090a))


### Bug Fixes

* **agent:** describe the delivery input as JSON text ([f7ded85](https://github.com/getmilpa/app-runtime/commit/f7ded8508b4157d3d770cb27acfa1464321b55cd))
* **agent:** describe the delivery input as JSON text ([087e14a](https://github.com/getmilpa/app-runtime/commit/087e14ae55f4ce08c95a0d2acd43168a70cc2dce))

## [0.160.2](https://github.com/getmilpa/app-runtime/compare/v0.160.1...v0.160.2) (2026-09-15)


### Bug Fixes

* require current producer termination before closing a run ([82dbc68](https://github.com/getmilpa/app-runtime/commit/82dbc68b4782f0ef5af16f1b1a5370ea1692f9e7))
* require current producer termination before closing a run ([214a819](https://github.com/getmilpa/app-runtime/commit/214a819aa71cd8efe36300371eddd1c38b0edb69))

## [0.160.1](https://github.com/getmilpa/app-runtime/compare/v0.160.0...v0.160.1) (2026-09-14)


### Bug Fixes

* **agent:** preserve directed review evidence across catalogue queries ([#454](https://github.com/getmilpa/app-runtime/issues/454)) ([88f4482](https://github.com/getmilpa/app-runtime/commit/88f44822988c39f4ff18b25d76f6934d2a05849d))

## [0.160.0](https://github.com/getmilpa/app-runtime/compare/v0.159.1...v0.160.0) (2026-09-14)


### Features

* expose native candidate test and screen evidence (greenhouse 0381/0698) ([ad49780](https://github.com/getmilpa/app-runtime/commit/ad49780aad820263c2d38f0c18e4d663f3cbb181))
* join native candidate, test and screen evidence ([4177096](https://github.com/getmilpa/app-runtime/commit/4177096eb4af6b42739b9968a9458af7850a31e3))

## [0.159.1](https://github.com/getmilpa/app-runtime/compare/v0.159.0...v0.159.1) (2026-09-14)


### Bug Fixes

* preserve failed trial test results in the native error channel ([7188fb8](https://github.com/getmilpa/app-runtime/commit/7188fb8b452d0cd1bea85030484c2855a77f3431))
* preserve failed trial test results through the native error channel (0695) ([a11eba2](https://github.com/getmilpa/app-runtime/commit/a11eba2f08a43c2a111617d74ee06baa71ea9e9e))

## [0.159.0](https://github.com/getmilpa/app-runtime/compare/v0.158.4...v0.159.0) (2026-09-14)


### Features

* expose candidate state through the native SDK and operation ([bf03a63](https://github.com/getmilpa/app-runtime/commit/bf03a639eb4a41322b2a991ce976d866331d9bc4))
* expose candidate state through the native SDK and operation ([6a6e676](https://github.com/getmilpa/app-runtime/commit/6a6e6765084f05d0b5f4e8b1ec4707cfa130216d))

## [0.158.4](https://github.com/getmilpa/app-runtime/compare/v0.158.3...v0.158.4) (2026-09-13)


### Bug Fixes

* enforce active session withdrawal before execution ([cfeab91](https://github.com/getmilpa/app-runtime/commit/cfeab911c77025fb703b4b309cef62cc95496fc2))
* enforce current session withdrawal in the consent bridge ([c8b61a4](https://github.com/getmilpa/app-runtime/commit/c8b61a493a3c6679e2f6f4afe52c7959b4c07569))

## [0.158.3](https://github.com/getmilpa/app-runtime/compare/v0.158.2...v0.158.3) (2026-09-13)


### Bug Fixes

* connect host input observers to the resident runner ([eb2380a](https://github.com/getmilpa/app-runtime/commit/eb2380a7f30d13e67d5e111d16e2681cd5efcb57))
* connect host input observers to the resident runner (greenhouse 0351/0668) ([02f68c5](https://github.com/getmilpa/app-runtime/commit/02f68c559b7a638606472237a709cbead36be26b))

## [0.158.2](https://github.com/getmilpa/app-runtime/compare/v0.158.1...v0.158.2) (2026-09-13)


### Bug Fixes

* retain test failure histories by witnessed inputs ([f2e49c5](https://github.com/getmilpa/app-runtime/commit/f2e49c5e54cda44c40fa2f9f49d26fb636fbee65))
* retain test failure histories by witnessed inputs ([52c9bb8](https://github.com/getmilpa/app-runtime/commit/52c9bb82b4c8b91556fa6c640e1aca91a3a631e5))

## [0.158.1](https://github.com/getmilpa/app-runtime/compare/v0.158.0...v0.158.1) (2026-09-13)


### Bug Fixes

* renew trial plans when copied host inputs change ([683e099](https://github.com/getmilpa/app-runtime/commit/683e099b74105f14d4eda90250c665f1d989adbc))
* renew trial plans when copied host inputs change (0347/0664) ([76ca94c](https://github.com/getmilpa/app-runtime/commit/76ca94c80a7fdaf9efc0203cc4a402a5591a4e7e))

## [0.158.0](https://github.com/getmilpa/app-runtime/compare/v0.157.7...v0.158.0) (2026-09-13)


### Features

* derive progress from native file effects ([e7dafa0](https://github.com/getmilpa/app-runtime/commit/e7dafa08df22b525398be77d3fb145b12824431e))
* derive progress from native file effects (0346/0663) ([e2a8051](https://github.com/getmilpa/app-runtime/commit/e2a8051d5b6527036052d6139d41051090c153f1))

## [0.157.7](https://github.com/getmilpa/app-runtime/compare/v0.157.6...v0.157.7) (2026-09-12)


### Bug Fixes

* bound semantic recovery by measured progress ([3e204fb](https://github.com/getmilpa/app-runtime/commit/3e204fb3e0ec43e86705ca21eebc43f0bac811f3))
* bound semantic recovery by measured progress (greenhouse 0343) ([a28f684](https://github.com/getmilpa/app-runtime/commit/a28f68430b4d162d3a7de5a9de28716fec0f47fe))

## [0.157.6](https://github.com/getmilpa/app-runtime/compare/v0.157.5...v0.157.6) (2026-09-12)


### Bug Fixes

* drain both trial output channels before waiting for exit (0341) ([aaefeb1](https://github.com/getmilpa/app-runtime/commit/aaefeb1799d9e44818833c14926978fdbc1d944f))
* drain both trial output channels without deadlocking ([40708bd](https://github.com/getmilpa/app-runtime/commit/40708bde23c33e6d4f3f589242236e2e0a731372))

## [0.157.5](https://github.com/getmilpa/app-runtime/compare/v0.157.4...v0.157.5) (2026-09-12)


### Bug Fixes

* align tool offers with progress recovery ([bfe8624](https://github.com/getmilpa/app-runtime/commit/bfe862467f931916411c1f1351288a092c63ecee))
* align tool offers with progress recovery (greenhouse 0340) ([68570d5](https://github.com/getmilpa/app-runtime/commit/68570d57e04306ec20dec7c21142b46a5d790c8b))

## [0.157.4](https://github.com/getmilpa/app-runtime/compare/v0.157.3...v0.157.4) (2026-09-12)


### Bug Fixes

* derive recovery from recorded semantic progress ([c0de88e](https://github.com/getmilpa/app-runtime/commit/c0de88e03e09cca3c9fe3f2688cb280db2e055ba))
* derive recovery from recorded semantic progress ([7a62102](https://github.com/getmilpa/app-runtime/commit/7a62102f4a90a51979d83e91874e582f0a30fd19))

## [0.157.3](https://github.com/getmilpa/app-runtime/compare/v0.157.2...v0.157.3) (2026-09-12)


### Bug Fixes

* require current evidence for recorded-work closure ([9ce9a76](https://github.com/getmilpa/app-runtime/commit/9ce9a7645617f5d27465040e655ce2991aedc38f))
* require current evidence for recorded-work closure ([190c29f](https://github.com/getmilpa/app-runtime/commit/190c29fac380f7233b2a1001e144f53891d8c37a))

## [0.157.2](https://github.com/getmilpa/app-runtime/compare/v0.157.1...v0.157.2) (2026-09-12)


### Bug Fixes

* allow verified multipart implementation within plugin authority ([a964519](https://github.com/getmilpa/app-runtime/commit/a9645199aa082aecdb0930bbc1f5957dd8eaa8d6))
* allow verified multipart implementation within plugin authority ([2f8fbe9](https://github.com/getmilpa/app-runtime/commit/2f8fbe97803f1f19ae08c6801f6f677861e4ebb2))

## [0.157.1](https://github.com/getmilpa/app-runtime/compare/v0.157.0...v0.157.1) (2026-09-12)


### Bug Fixes

* **agent:** retain screen drafts in the host review lifecycle ([661a1d5](https://github.com/getmilpa/app-runtime/commit/661a1d564f853208e8e247b8debeb34225a90861))
* **agent:** retain screen drafts in the host review lifecycle ([2456144](https://github.com/getmilpa/app-runtime/commit/2456144c6d6cfc26c24bd8123d318970b4984888))
* **agent:** return the configured screen review links ([c0bd2b9](https://github.com/getmilpa/app-runtime/commit/c0bd2b9176e9255d8736944f44ef715456fe3076))

## [0.157.0](https://github.com/getmilpa/app-runtime/compare/v0.156.1...v0.157.0) (2026-09-12)


### Features

* **web:** review isolated immutable screen drafts before activation ([0e029ce](https://github.com/getmilpa/app-runtime/commit/0e029ceb62ac3b6309fcf7c25eb018f9f6bfdc19))
* **web:** review isolated immutable screen drafts before activation ([4d19c20](https://github.com/getmilpa/app-runtime/commit/4d19c20153d51a55945d6b791434d7c4def192ad))


### Bug Fixes

* **web:** restore baselines without requiring preview opt-in ([755677f](https://github.com/getmilpa/app-runtime/commit/755677f150896281bd4b1201fe840c382ede2776))
* **web:** restore baselines without requiring preview opt-in ([e64b8f5](https://github.com/getmilpa/app-runtime/commit/e64b8f57cc5843dcc3db3293da73346888ab7295))

## [0.156.1](https://github.com/getmilpa/app-runtime/compare/v0.156.0...v0.156.1) (2026-09-12)


### Bug Fixes

* preserve resources composed inside app component renderers ([887cf74](https://github.com/getmilpa/app-runtime/commit/887cf7480c48d4b42ad12e8a9950af131ff3137d))
* preserve resources composed inside app component renderers ([4d21b54](https://github.com/getmilpa/app-runtime/commit/4d21b54e2f472da0522af770aada966f4528afd8))

## [0.156.0](https://github.com/getmilpa/app-runtime/compare/v0.155.0...v0.156.0) (2026-09-12)


### Features

* resolve declared screens through the live registries ([#417](https://github.com/getmilpa/app-runtime/issues/417)) ([fe84786](https://github.com/getmilpa/app-runtime/commit/fe84786329d8a13c29dd72f9cb052f9c2f085abd))

## [0.155.0](https://github.com/getmilpa/app-runtime/compare/v0.154.1...v0.155.0) (2026-09-12)


### Features

* serve complete screen documents and reject invalid trees ([#415](https://github.com/getmilpa/app-runtime/issues/415)) ([d33d810](https://github.com/getmilpa/app-runtime/commit/d33d810c56e4c89f5fa86af3e2aab45f9f3096d2))

## [0.154.1](https://github.com/getmilpa/app-runtime/compare/v0.154.0...v0.154.1) (2026-09-12)


### Bug Fixes

* apply current enrollment scopes to passkey requests ([e8d9234](https://github.com/getmilpa/app-runtime/commit/e8d9234c278048e82d8955c224f2f539972abad5))

## [0.154.0](https://github.com/getmilpa/app-runtime/compare/v0.152.0...v0.154.0) (2026-09-12)


### ⚠ BREAKING CHANGES

* **authoring:** finite callers need exact plugin write scopes for authoring, a plugin test path, and an available confined runner; other mutations with empty declared scopes now refuse finite callers. Agent bookkeeping declares agent:run. Complete implementation bodies must omit mode.

### Features

* **authoring:** enforce plugin write authority through export ([5f367a3](https://github.com/getmilpa/app-runtime/commit/5f367a3acbfa5bf10e1be1984679b010a9f1198a))

## [0.152.0](https://github.com/getmilpa/app-runtime/compare/v0.151.4...v0.152.0) (2026-09-11)


### Features

* **auth:** the scope judge gets someone to judge — a presented token bounds a governed call ([#409](https://github.com/getmilpa/app-runtime/issues/409)) ([0df6673](https://github.com/getmilpa/app-runtime/commit/0df667355369c39560102cc7f563aa84e70a3cc6))


### Bug Fixes

* **ceremony:** it derives its design-system URLs instead of typing them ([#408](https://github.com/getmilpa/app-runtime/issues/408)) ([9995fde](https://github.com/getmilpa/app-runtime/commit/9995fde8e6f615af8ee5eb0e683251486bc7a953))

## [0.151.4](https://github.com/getmilpa/app-runtime/compare/v0.151.3...v0.151.4) (2026-09-11)


### Bug Fixes

* **house:start:** it says what it could not know, and its two lists speak one vocabulary ([#406](https://github.com/getmilpa/app-runtime/issues/406)) ([a5286aa](https://github.com/getmilpa/app-runtime/commit/a5286aaa373cadd84e2e59ca88c8ac5c812942b3))

## [0.151.3](https://github.com/getmilpa/app-runtime/compare/v0.151.2...v0.151.3) (2026-09-11)


### Bug Fixes

* **hints:** every hint can be typed too, and six of them stop speaking Spanish ([#404](https://github.com/getmilpa/app-runtime/issues/404)) ([8335ba6](https://github.com/getmilpa/app-runtime/commit/8335ba61bcae41f93854e7e0d3e8a381d4baefac))

## [0.151.2](https://github.com/getmilpa/app-runtime/compare/v0.151.1...v0.151.2) (2026-09-11)


### Bug Fixes

* **house:start:** every command it prints can be typed, and the first screen halves ([#402](https://github.com/getmilpa/app-runtime/issues/402)) ([f1150ee](https://github.com/getmilpa/app-runtime/commit/f1150ee5718995d24d691b1dd83b8672ddea48d6))

## [0.151.1](https://github.com/getmilpa/app-runtime/compare/v0.151.0...v0.151.1) (2026-09-10)


### Bug Fixes

* framework:diff declared None while writing, so the read stopped writing ([#400](https://github.com/getmilpa/app-runtime/issues/400)) ([71ec4ed](https://github.com/getmilpa/app-runtime/commit/71ec4ed9b9455bb1e7d4c7f7cea1aa8bcb51cabe))

## [0.151.0](https://github.com/getmilpa/app-runtime/compare/v0.150.1...v0.151.0) (2026-09-10)


### Features

* the framework's provenance becomes operations, and applying one is a governed act ([#398](https://github.com/getmilpa/app-runtime/issues/398)) ([83fd57b](https://github.com/getmilpa/app-runtime/commit/83fd57be7963944ebcee31a4081acfc8b44140e6))

## [0.150.1](https://github.com/getmilpa/app-runtime/compare/v0.150.0...v0.150.1) (2026-09-10)


### Bug Fixes

* a silence about the model names the cause it actually had ([#396](https://github.com/getmilpa/app-runtime/issues/396)) ([7167151](https://github.com/getmilpa/app-runtime/commit/716715149ad5d373644d719eec529f5459ab31c1))

## [0.150.0](https://github.com/getmilpa/app-runtime/compare/v0.149.2...v0.150.0) (2026-09-10)


### Features

* **stack:** a fresh app can see the services its own plugins declared, with no panel ([#394](https://github.com/getmilpa/app-runtime/issues/394)) ([7b87c57](https://github.com/getmilpa/app-runtime/commit/7b87c5714b2904e7198ee4706a46cc25387c7884))

## [0.149.2](https://github.com/getmilpa/app-runtime/compare/v0.149.1...v0.149.2) (2026-09-10)


### Bug Fixes

* **security:** four operations that demanded consent declared nothing a policy could judge ([#392](https://github.com/getmilpa/app-runtime/issues/392)) ([d5cabcc](https://github.com/getmilpa/app-runtime/commit/d5cabcc47cc75239c1498c358c6bd9e2eea2434b))

## [0.149.1](https://github.com/getmilpa/app-runtime/compare/v0.149.0...v0.149.1) (2026-09-10)


### Bug Fixes

* **security:** provider:declare demands identity, not just a confirm token ([#390](https://github.com/getmilpa/app-runtime/issues/390)) ([0ee20e2](https://github.com/getmilpa/app-runtime/commit/0ee20e23fe62a33309c316d69ca55a9edd316711))

## [0.149.0](https://github.com/getmilpa/app-runtime/compare/v0.148.0...v0.149.0) (2026-09-10)


### Features

* **config:** a secret has somewhere to live, and a governed operation puts it there ([#388](https://github.com/getmilpa/app-runtime/issues/388)) ([8ff0540](https://github.com/getmilpa/app-runtime/commit/8ff0540d4cba4bc07865353999ff824b0ff9fc77))

## [0.148.0](https://github.com/getmilpa/app-runtime/compare/v0.147.1...v0.148.0) (2026-09-10)


### Features

* **operations:** agent:model — which model this app can actually talk to ([#386](https://github.com/getmilpa/app-runtime/issues/386)) ([ed79c8e](https://github.com/getmilpa/app-runtime/commit/ed79c8e452c4410c67f740c206a0f11e830b5e34))

## [0.147.1](https://github.com/getmilpa/app-runtime/compare/v0.147.0...v0.147.1) (2026-09-10)


### Bug Fixes

* **support:** the capability answer declares every key it gives ([#384](https://github.com/getmilpa/app-runtime/issues/384)) ([4ec1b0c](https://github.com/getmilpa/app-runtime/commit/4ec1b0cb5394cc688c9a0286d265b15a1289face))

## [0.147.0](https://github.com/getmilpa/app-runtime/compare/v0.146.0...v0.147.0) (2026-09-10)


### Features

* **config:** the authority says where the endpoint came from, and whether a model answers ([#382](https://github.com/getmilpa/app-runtime/issues/382)) ([aa3be55](https://github.com/getmilpa/app-runtime/commit/aa3be5592956baf851fa92d043ad4c379aa76343))

## [0.146.0](https://github.com/getmilpa/app-runtime/compare/v0.145.2...v0.146.0) (2026-09-10)


### Features

* **web:** the passkey ceremony is composed of Milpa Components ([#381](https://github.com/getmilpa/app-runtime/issues/381)) ([24837ae](https://github.com/getmilpa/app-runtime/commit/24837ae8edd307b2b01277f1be522cd5080842ff))


### Bug Fixes

* **tests:** parse EVERY inline script a ceremony page ships, not the first one ([#379](https://github.com/getmilpa/app-runtime/issues/379)) ([61ab710](https://github.com/getmilpa/app-runtime/commit/61ab7106e6c91b18fa115335b2833c256dad1222))

## [0.145.2](https://github.com/getmilpa/app-runtime/compare/v0.145.1...v0.145.2) (2026-09-09)


### Bug Fixes

* **passkey:** the enroll script never parsed, so the button did nothing ([#377](https://github.com/getmilpa/app-runtime/issues/377)) ([3f568e0](https://github.com/getmilpa/app-runtime/commit/3f568e033e784c2197e8e1e1f6c4cfda005ebe46))

## [0.145.1](https://github.com/getmilpa/app-runtime/compare/v0.145.0...v0.145.1) (2026-09-09)


### Bug Fixes

* **passkey:** a gate does not teach the framework ([#375](https://github.com/getmilpa/app-runtime/issues/375)) ([e362beb](https://github.com/getmilpa/app-runtime/commit/e362bebafc806a8ea562178aa605f3b2178baaf6))

## [0.145.0](https://github.com/getmilpa/app-runtime/compare/v0.144.2...v0.145.0) (2026-09-09)


### Features

* **agent:** a paused turn carries its question, not only a CLI hint ([#373](https://github.com/getmilpa/app-runtime/issues/373)) ([95faf43](https://github.com/getmilpa/app-runtime/commit/95faf43a182df5ac923e89be041755008e5d67e3))

## [0.144.2](https://github.com/getmilpa/app-runtime/compare/v0.144.1...v0.144.2) (2026-09-09)


### Bug Fixes

* installing a capability does not pin the house out of its next minor ([#371](https://github.com/getmilpa/app-runtime/issues/371)) ([7af030a](https://github.com/getmilpa/app-runtime/commit/7af030a8a6aae89886b1206aedf350fe8959c431))

## [0.144.1](https://github.com/getmilpa/app-runtime/compare/v0.144.0...v0.144.1) (2026-09-09)


### Bug Fixes

* the floor can name what it invites ([#369](https://github.com/getmilpa/app-runtime/issues/369)) ([d54b0bf](https://github.com/getmilpa/app-runtime/commit/d54b0bf38d7d92beaaac385454ea6953ad2c8203))

## [0.144.0](https://github.com/getmilpa/app-runtime/compare/v0.143.0...v0.144.0) (2026-09-09)


### Features

* the offline floor knows the panel ([#367](https://github.com/getmilpa/app-runtime/issues/367)) ([1612511](https://github.com/getmilpa/app-runtime/commit/1612511d7bad6901dd101d5fd87f3aa014d0fa27))

## [0.143.0](https://github.com/getmilpa/app-runtime/compare/v0.142.0...v0.143.0) (2026-09-09)


### Features

* an override happens because a human said so ([#365](https://github.com/getmilpa/app-runtime/issues/365)) ([727df10](https://github.com/getmilpa/app-runtime/commit/727df102a1db8c98abbac1a517b6da7d14d12b92))

## [0.142.0](https://github.com/getmilpa/app-runtime/compare/v0.141.0...v0.142.0) (2026-09-09)


### Features

* a live page carries what its component declared ([#363](https://github.com/getmilpa/app-runtime/issues/363)) ([1fe1585](https://github.com/getmilpa/app-runtime/commit/1fe1585b16d0986672cb43e65f96fbe972882f62))

## [0.141.0](https://github.com/getmilpa/app-runtime/compare/v0.140.0...v0.141.0) (2026-09-09)


### Features

* the ceremony composes the mark instead of drawing it ([#361](https://github.com/getmilpa/app-runtime/issues/361)) ([5328139](https://github.com/getmilpa/app-runtime/commit/5328139b029ff3a703c812de64e8ff728e2da845))

## [0.140.0](https://github.com/getmilpa/app-runtime/compare/v0.139.1...v0.140.0) (2026-09-09)


### Features

* the passkey ceremony looks like the house, without needing the panel ([#359](https://github.com/getmilpa/app-runtime/issues/359)) ([2947e6d](https://github.com/getmilpa/app-runtime/commit/2947e6d013c25962b0a8d6e95f8a99b25a091349))

## [0.139.1](https://github.com/getmilpa/app-runtime/compare/v0.139.0...v0.139.1) (2026-09-09)


### Bug Fixes

* every command the house teaches actually runs, and a blind house says so first ([#357](https://github.com/getmilpa/app-runtime/issues/357)) ([f0e3db0](https://github.com/getmilpa/app-runtime/commit/f0e3db0f8d433261efe3e0c7513a558cd72e2d5f))

## [0.139.0](https://github.com/getmilpa/app-runtime/compare/v0.138.0...v0.139.0) (2026-09-09)


### Features

* a capability declares its plugin, and the catalogue teaches the governed door ([#355](https://github.com/getmilpa/app-runtime/issues/355)) ([cb6bb7a](https://github.com/getmilpa/app-runtime/commit/cb6bb7a0aa8782afecf6f8fbd563c9c2ec5f4f58))

## [0.138.0](https://github.com/getmilpa/app-runtime/compare/v0.137.0...v0.138.0) (2026-09-09)


### Features

* the capability index tells a page from a listing, and refuses by name ([#353](https://github.com/getmilpa/app-runtime/issues/353)) ([8e124e8](https://github.com/getmilpa/app-runtime/commit/8e124e86a18df76112f4a6007981b85598fd2627))

## [0.137.0](https://github.com/getmilpa/app-runtime/compare/v0.136.1...v0.137.0) (2026-09-09)


### Features

* report both numbers behind the context window, not just the winner ([#351](https://github.com/getmilpa/app-runtime/issues/351)) ([da772ed](https://github.com/getmilpa/app-runtime/commit/da772edcfb0c995fe2dc1538e846ed901093b075))

## [0.136.1](https://github.com/getmilpa/app-runtime/compare/v0.136.0...v0.136.1) (2026-09-09)


### Bug Fixes

* name the context window's type at the site that reads it ([#349](https://github.com/getmilpa/app-runtime/issues/349)) ([bff650d](https://github.com/getmilpa/app-runtime/commit/bff650df068eb869bc627784fab7b8a651f59626))

## [0.136.0](https://github.com/getmilpa/app-runtime/compare/v0.135.0...v0.136.0) (2026-09-08)


### Features

* the context window is the smaller of what was declared and what the provider allocated ([#347](https://github.com/getmilpa/app-runtime/issues/347)) ([3d2185a](https://github.com/getmilpa/app-runtime/commit/3d2185a0d438e4e4399ce7edd4737be5cda19f56))

## [0.135.0](https://github.com/getmilpa/app-runtime/compare/v0.134.0...v0.135.0) (2026-09-08)


### Features

* the event catalogue answers for the app, not for the process ([#344](https://github.com/getmilpa/app-runtime/issues/344)) ([fbaf16e](https://github.com/getmilpa/app-runtime/commit/fbaf16eeff896457ab3a401e6e2d8ff0e7afa66a))

## [0.134.0](https://github.com/getmilpa/app-runtime/compare/v0.133.3...v0.134.0) (2026-09-08)


### Features

* events:catalogue — the house counts what was declared against what was fired ([#342](https://github.com/getmilpa/app-runtime/issues/342)) ([d71b7aa](https://github.com/getmilpa/app-runtime/commit/d71b7aac55dbc3fa35c564158c2fb0c28d391b2f))

## [0.133.3](https://github.com/getmilpa/app-runtime/compare/v0.133.2...v0.133.3) (2026-09-08)


### Bug Fixes

* a read without a profile asks once — the session door reads the same ceiling the tool-runtime gate does ([#340](https://github.com/getmilpa/app-runtime/issues/340)) ([d38056f](https://github.com/getmilpa/app-runtime/commit/d38056fe88efacde23a7cfff1936e37d6a25b801))

## [0.133.2](https://github.com/getmilpa/app-runtime/compare/v0.133.1...v0.133.2) (2026-09-08)


### Bug Fixes

* the door sees the app as it grows — a step that switches a capability on is followed by a step the door can judge ([#338](https://github.com/getmilpa/app-runtime/issues/338)) ([4dca914](https://github.com/getmilpa/app-runtime/commit/4dca91415fd6a2ae14d92353f5337720707d985d))

## [0.133.1](https://github.com/getmilpa/app-runtime/compare/v0.133.0...v0.133.1) (2026-09-08)


### Bug Fixes

* a yes for other arguments asks again — the session door judges the same call the tool-runtime gate does ([#336](https://github.com/getmilpa/app-runtime/issues/336)) ([60a5432](https://github.com/getmilpa/app-runtime/commit/60a5432d7f78e880615b0d2155dbda92ade0234d))

## [0.133.0](https://github.com/getmilpa/app-runtime/compare/v0.132.1...v0.133.0) (2026-09-08)


### Features

* the governed door runs without the model gateway — ConsentBridge on tool-runtime's gate ([#334](https://github.com/getmilpa/app-runtime/issues/334)) ([9e8989a](https://github.com/getmilpa/app-runtime/commit/9e8989a3c50d1fdac4b8e2d896a8ae7f1a261a14))

## [0.132.1](https://github.com/getmilpa/app-runtime/compare/v0.132.0...v0.132.1) (2026-09-08)


### Bug Fixes

* a recipe refuses without its gate instead of crashing, and house:start names the governed runtime first ([#332](https://github.com/getmilpa/app-runtime/issues/332)) ([ce2ec92](https://github.com/getmilpa/app-runtime/commit/ce2ec9249f67e1af38acbf6f98ff2a2eb217a8f9))

## [0.132.0](https://github.com/getmilpa/app-runtime/compare/v0.131.1...v0.132.0) (2026-09-08)


### Features

* capabilities:enable identity opens the door — by id, plugin declared, relying party written ([#330](https://github.com/getmilpa/app-runtime/issues/330)) ([a170f38](https://github.com/getmilpa/app-runtime/commit/a170f3821f17e3be96a9ce947087ffba254367bf))
* the first hour — house:start, routes:list and serve ([#329](https://github.com/getmilpa/app-runtime/issues/329)) ([6c0bbb8](https://github.com/getmilpa/app-runtime/commit/6c0bbb8979f64c38cf73513e8edcc578c57b384d))

## [0.131.1](https://github.com/getmilpa/app-runtime/compare/v0.131.0...v0.131.1) (2026-09-08)


### Bug Fixes

* **deps:** an app with milpa/agent older than 0.43 is refused, not broken ([#327](https://github.com/getmilpa/app-runtime/issues/327)) ([1137306](https://github.com/getmilpa/app-runtime/commit/1137306c19a88cf548a3fde36be0422bd7c2d448))

## [0.131.0](https://github.com/getmilpa/app-runtime/compare/v0.130.2...v0.131.0) (2026-09-08)


### Features

* **session:** every door names who started the session in its opening event ([#325](https://github.com/getmilpa/app-runtime/issues/325)) ([c46da5e](https://github.com/getmilpa/app-runtime/commit/c46da5e8e21441414b182f1339c447f09c15b75b))

## [0.130.2](https://github.com/getmilpa/app-runtime/compare/v0.130.1...v0.130.2) (2026-09-08)


### Bug Fixes

* **agent:** the agent's tools are executed by whoever called the turn, and a sequence runs in its own session ([#322](https://github.com/getmilpa/app-runtime/issues/322)) ([2907342](https://github.com/getmilpa/app-runtime/commit/29073426e83f9283cb70e8c8ae5a3fd4f36e5ae5))

## [0.130.1](https://github.com/getmilpa/app-runtime/compare/v0.130.0...v0.130.1) (2026-09-08)


### Bug Fixes

* **sequence:** a sequence carries the grants the human gave, so an approved step runs on resume ([#320](https://github.com/getmilpa/app-runtime/issues/320)) ([52fb572](https://github.com/getmilpa/app-runtime/commit/52fb5722a8e1740738c22b7ee789bdd2f33b2748))

## [0.130.0](https://github.com/getmilpa/app-runtime/compare/v0.129.0...v0.130.0) (2026-09-07)


### Features

* **loan:** a borrowed ceiling is the least fixed point of the loan, not a pass in file order ([#318](https://github.com/getmilpa/app-runtime/issues/318)) ([69a0b54](https://github.com/getmilpa/app-runtime/commit/69a0b540c6afddfa01486246e217646d9659a40d))

## [0.129.0](https://github.com/getmilpa/app-runtime/compare/v0.128.1...v0.129.0) (2026-09-07)


### Features

* **sequence:** the ceiling of sequence:run rises with its steps ([#317](https://github.com/getmilpa/app-runtime/issues/317)) ([f5345d6](https://github.com/getmilpa/app-runtime/commit/f5345d6802e4e568943fc2e1069ff3a03d29fa21))


### Bug Fixes

* a resume is of the sequence that was NAMED, not of whatever the session held ([#315](https://github.com/getmilpa/app-runtime/issues/315)) ([c4ae8e3](https://github.com/getmilpa/app-runtime/commit/c4ae8e30e07a5c95b6c891b7e73b97282075b74a))

## [0.128.1](https://github.com/getmilpa/app-runtime/compare/v0.128.0...v0.128.1) (2026-09-07)


### Bug Fixes

* a read is not irreversible, and «withdraw what is irreversible» was taking every read ([#313](https://github.com/getmilpa/app-runtime/issues/313)) ([73e7265](https://github.com/getmilpa/app-runtime/commit/73e72658e6ae428f64fab4188a06a8ac60c41367))

## [0.128.0](https://github.com/getmilpa/app-runtime/compare/v0.127.0...v0.128.0) (2026-09-07)


### Features

* `sequence:run` — a human starts a declared sequence from the panel ([#311](https://github.com/getmilpa/app-runtime/issues/311)) ([40b8780](https://github.com/getmilpa/app-runtime/commit/40b8780a85ccdad0b64a9c107aae600dd3235e89))


### Bug Fixes

* a recipe is NAMED, not located — and whoever runs it is READ, not invented ([#309](https://github.com/getmilpa/app-runtime/issues/309)) ([89f2750](https://github.com/getmilpa/app-runtime/commit/89f27502eeb143d9b6cc84bd5bc032d16d6c12de))

## [0.127.0](https://github.com/getmilpa/app-runtime/compare/v0.126.0...v0.127.0) (2026-09-07)


### Features

* the forward call leaves its recipe in the ledger ([#307](https://github.com/getmilpa/app-runtime/issues/307)) ([c9d9a28](https://github.com/getmilpa/app-runtime/commit/c9d9a284e5480be547496a6821244e4934244332))

## [0.126.0](https://github.com/getmilpa/app-runtime/compare/v0.125.1...v0.126.0) (2026-09-07)


### Features

* the reversal falsifier, through the gate — two ceremonies, not one ([#305](https://github.com/getmilpa/app-runtime/issues/305)) ([bafb75a](https://github.com/getmilpa/app-runtime/commit/bafb75aa51bc9cd90cf6adede082ab591a1afd43))

## [0.125.1](https://github.com/getmilpa/app-runtime/compare/v0.125.0...v0.125.1) (2026-09-07)


### Bug Fixes

* screen:set-state is compensatable, and the doctor says when it could not ask ([#303](https://github.com/getmilpa/app-runtime/issues/303)) ([a7fa7ba](https://github.com/getmilpa/app-runtime/commit/a7fa7ba6a3cb7e929a2b4516169455601bd1d498))

## [0.125.0](https://github.com/getmilpa/app-runtime/compare/v0.124.0...v0.125.0) (2026-09-07)


### Features

* the three live prose rollbacks, and the doctor that finds the rest ([#301](https://github.com/getmilpa/app-runtime/issues/301)) ([53278af](https://github.com/getmilpa/app-runtime/commit/53278afd2746ff944f7bf5bf10068a5f3f6e3730))

## [0.124.0](https://github.com/getmilpa/app-runtime/compare/v0.123.1...v0.124.0) (2026-09-07)


### Features

* nineteen reads stop promising to undo what they never did ([#299](https://github.com/getmilpa/app-runtime/issues/299)) ([e43ce64](https://github.com/getmilpa/app-runtime/commit/e43ce642a1906e882bdf348d17afaafce70a5ae0))

## [0.123.1](https://github.com/getmilpa/app-runtime/compare/v0.123.0...v0.123.1) (2026-09-07)


### Bug Fixes

* **cli:** the panel's line in `coa list` sits in the same column as the others ([#297](https://github.com/getmilpa/app-runtime/issues/297)) ([61c6866](https://github.com/getmilpa/app-runtime/commit/61c6866b284597709366f3d4e001d39ff53350af))

## [0.123.0](https://github.com/getmilpa/app-runtime/compare/v0.122.0...v0.123.0) (2026-09-07)


### Features

* **cli:** `coa panel` — every section of this app, on one screen ([#295](https://github.com/getmilpa/app-runtime/issues/295)) ([da3e0b6](https://github.com/getmilpa/app-runtime/commit/da3e0b64d4f47565f452c17b5d40e036438fb6e5))

## [0.122.0](https://github.com/getmilpa/app-runtime/compare/v0.121.0...v0.122.0) (2026-09-07)


### Features

* the UI catalogue carries what an action is FOR, and says when nobody said ([#293](https://github.com/getmilpa/app-runtime/issues/293)) ([4b08d82](https://github.com/getmilpa/app-runtime/commit/4b08d829e9c51ed0264e7ed8c2dbc7aa12119a23))

## [0.121.0](https://github.com/getmilpa/app-runtime/compare/v0.120.2...v0.121.0) (2026-09-06)


### Features

* components:catalogue — the agent can ask what its own face is made of ([#291](https://github.com/getmilpa/app-runtime/issues/291)) ([4847a9d](https://github.com/getmilpa/app-runtime/commit/4847a9dd7b83134e477463e794d9fa958098866e))

## [0.120.2](https://github.com/getmilpa/app-runtime/compare/v0.120.1...v0.120.2) (2026-09-06)


### Bug Fixes

* the app root is asked or walked to, never taken from the working directory ([#289](https://github.com/getmilpa/app-runtime/issues/289)) ([3f56ae5](https://github.com/getmilpa/app-runtime/commit/3f56ae501e6d2a4a2ad4a98a88336b96a4cfbd41))

## [0.120.1](https://github.com/getmilpa/app-runtime/compare/v0.120.0...v0.120.1) (2026-09-05)


### Bug Fixes

* **identity:** an Authorization header silences the cookie even where nobody judges the Bearer ([#287](https://github.com/getmilpa/app-runtime/issues/287)) ([64e608f](https://github.com/getmilpa/app-runtime/commit/64e608fbf0a69b648ed244c0c95acccf16abc5e7))

## [0.120.0](https://github.com/getmilpa/app-runtime/compare/v0.119.0...v0.120.0) (2026-09-05)


### Features

* **identity:** the passkey session is a principal of the operations surface; driving the agent requires agent:run ([#285](https://github.com/getmilpa/app-runtime/issues/285)) ([b29d71a](https://github.com/getmilpa/app-runtime/commit/b29d71a13990bdfdad33d67b426844d17b7d4822))

## [0.119.0](https://github.com/getmilpa/app-runtime/compare/v0.118.0...v0.119.0) (2026-09-05)


### Features

* **identity:** the ledger keeps history on re-recognition and refuses a write it cannot make ([#283](https://github.com/getmilpa/app-runtime/issues/283)) ([7cb646a](https://github.com/getmilpa/app-runtime/commit/7cb646af4f9633629c2a7efd9f2aab345314126d))

## [0.118.0](https://github.com/getmilpa/app-runtime/compare/v0.117.0...v0.118.0) (2026-09-05)


### Features

* **passkey:** refuse to boot without milpa/auth and name a patched WebAuthn API ([#281](https://github.com/getmilpa/app-runtime/issues/281)) ([3f6fbe1](https://github.com/getmilpa/app-runtime/commit/3f6fbe1de6fbb3f22abc11b53fc04bbaa5bcacbe))

## [0.117.0](https://github.com/getmilpa/app-runtime/compare/v0.116.0...v0.117.0) (2026-09-05)


### Features

* the passkey gate — a declared middleware, a sign-in page, allowCredentials for non-discoverable keys ([#279](https://github.com/getmilpa/app-runtime/issues/279)) ([7ccc40b](https://github.com/getmilpa/app-runtime/commit/7ccc40b292286bc29ec8f2a93ccb4a7e4be8ab95))

## [0.116.0](https://github.com/getmilpa/app-runtime/compare/v0.115.0...v0.116.0) (2026-09-04)


### Features

* agent:goal — the standing intent can change mid-session; agent:mode over http; skill:invoke is the human's door ([#277](https://github.com/getmilpa/app-runtime/issues/277)) ([e0fc52d](https://github.com/getmilpa/app-runtime/commit/e0fc52d2f73be386ec534e624b17e4a5194037a0))

## [0.115.0](https://github.com/getmilpa/app-runtime/compare/v0.114.0...v0.115.0) (2026-09-04)


### Features

* capabilities:enable gains the http surface — the grant travels there now ([#275](https://github.com/getmilpa/app-runtime/issues/275)) ([b97d609](https://github.com/getmilpa/app-runtime/commit/b97d609a94303bbc2fc2165452ba150a0186f7cc))

## [0.114.0](https://github.com/getmilpa/app-runtime/compare/v0.113.0...v0.114.0) (2026-09-04)


### Features

* the agent op reports the provider's real token cost — absent, not zero ([#273](https://github.com/getmilpa/app-runtime/issues/273)) ([47bd0f7](https://github.com/getmilpa/app-runtime/commit/47bd0f704d977dbfd2ad5a42ae87ad8430a8e282))

## [0.113.0](https://github.com/getmilpa/app-runtime/compare/v0.112.1...v0.113.0) (2026-09-04)


### Features

* stream the model's reasoning to the session's live topic ([#272](https://github.com/getmilpa/app-runtime/issues/272)) ([4878be8](https://github.com/getmilpa/app-runtime/commit/4878be8a3a8eb7139eb14a53d06bf93bbe0b86dd))
* the agent operation runs over the HTTP surface ([#270](https://github.com/getmilpa/app-runtime/issues/270)) ([e1510fa](https://github.com/getmilpa/app-runtime/commit/e1510fa93b38adb122843022b211dc0c116154f3))

## [0.112.1](https://github.com/getmilpa/app-runtime/compare/v0.112.0...v0.112.1) (2026-09-03)


### Bug Fixes

* **passkey:** declare PluginMetadata so PasskeyPlugin can be listed in config/plugins.php ([#268](https://github.com/getmilpa/app-runtime/issues/268)) ([4c694e6](https://github.com/getmilpa/app-runtime/commit/4c694e6d3f74c890575fc879a46d0831ad9c5642))

## [0.112.0](https://github.com/getmilpa/app-runtime/compare/v0.111.0...v0.112.0) (2026-09-03)


### Features

* **passkey:** enroll prefers a cross-platform key with user verification required ([#266](https://github.com/getmilpa/app-runtime/issues/266)) ([2572bd5](https://github.com/getmilpa/app-runtime/commit/2572bd565ce74b03529b061f59d60c02895b5a41))

## [0.111.0](https://github.com/getmilpa/app-runtime/compare/v0.110.0...v0.111.0) (2026-09-02)


### Features

* a passkey enrollment page — the last mile for a real device ([#264](https://github.com/getmilpa/app-runtime/issues/264)) ([15c3263](https://github.com/getmilpa/app-runtime/commit/15c3263c9e19b961c5c7345263732f5285271209))

## [0.110.0](https://github.com/getmilpa/app-runtime/compare/v0.109.0...v0.110.0) (2026-09-02)


### Features

* the browser ceremony for a proof-backed intent (passkey over HTTP) ([#262](https://github.com/getmilpa/app-runtime/issues/262)) ([e9a96a5](https://github.com/getmilpa/app-runtime/commit/e9a96a5bc6a83d3ff09785d7150f36b870024205))

## [0.109.0](https://github.com/getmilpa/app-runtime/compare/v0.108.0...v0.109.0) (2026-09-02)


### Features

* PasskeyIntentAdmission — the recording channel's verified YES, a real proof ([#260](https://github.com/getmilpa/app-runtime/issues/260)) ([2da5d76](https://github.com/getmilpa/app-runtime/commit/2da5d76975ce325e1c1cb513bd55be97c41c6b4e))

## [0.108.0](https://github.com/getmilpa/app-runtime/compare/v0.107.0...v0.108.0) (2026-09-02)


### Features

* the intent gate does not adjudicate the model's interpretation ([#258](https://github.com/getmilpa/app-runtime/issues/258)) ([42722bb](https://github.com/getmilpa/app-runtime/commit/42722bbd2cbd94a987e61fec762c1a641ad8dc6c))

## [0.107.0](https://github.com/getmilpa/app-runtime/compare/v0.106.0...v0.107.0) (2026-09-02)


### Features

* progress recovery prescribes — the gate refuses exploration after a stall ([#256](https://github.com/getmilpa/app-runtime/issues/256)) ([5749dc4](https://github.com/getmilpa/app-runtime/commit/5749dc42c84ed9cd596dc614bd1a3a9689513894))

## [0.106.0](https://github.com/getmilpa/app-runtime/compare/v0.105.0...v0.106.0) (2026-09-02)


### Features

* entity:contract — a generated entity's semantics, proven by execution ([#254](https://github.com/getmilpa/app-runtime/issues/254)) ([c202bd0](https://github.com/getmilpa/app-runtime/commit/c202bd07812ee508d8dc5f211d8ed2640b9961dd))

## [0.105.0](https://github.com/getmilpa/app-runtime/compare/v0.104.0...v0.105.0) (2026-09-02)


### Features

* work:snapshot operation — the session's work state in one call ([#252](https://github.com/getmilpa/app-runtime/issues/252)) ([d650704](https://github.com/getmilpa/app-runtime/commit/d650704c4a10ab1d120e8f67facf7df56220799f))

## [0.104.0](https://github.com/getmilpa/app-runtime/compare/v0.103.0...v0.104.0) (2026-09-02)


### Features

* the judge closes a served screen only while it is still served ([#250](https://github.com/getmilpa/app-runtime/issues/250)) ([6a41b53](https://github.com/getmilpa/app-runtime/commit/6a41b5393a95f267c909119598def6195bd51a34))

## [0.103.0](https://github.com/getmilpa/app-runtime/compare/v0.102.1...v0.103.0) (2026-09-02)


### Features

* the judge closes a served screen by predicate, not producer ([#248](https://github.com/getmilpa/app-runtime/issues/248)) ([d26d6e5](https://github.com/getmilpa/app-runtime/commit/d26d6e54033f40822b9bf4dde46a5ce8f80b42db))

## [0.102.1](https://github.com/getmilpa/app-runtime/compare/v0.102.0...v0.102.1) (2026-09-02)


### Bug Fixes

* keep dry-run calls read-only ([#246](https://github.com/getmilpa/app-runtime/issues/246)) ([9d25ab6](https://github.com/getmilpa/app-runtime/commit/9d25ab6ec776d160302c4b36ffff3759f0a76334))

## [0.102.0](https://github.com/getmilpa/app-runtime/compare/v0.101.0...v0.102.0) (2026-09-02)


### Features

* the declared context reaches the orchestrator — intra-leg budget wired ([#244](https://github.com/getmilpa/app-runtime/issues/244)) ([738f00c](https://github.com/getmilpa/app-runtime/commit/738f00c1f3ccdb239f155b1f0f08d346ca2454ca))

## [0.101.0](https://github.com/getmilpa/app-runtime/compare/v0.100.0...v0.101.0) (2026-09-02)


### Features

* the progress probe over the live stream, wired to the forced choice (greenhouse decisions/0185) ([#242](https://github.com/getmilpa/app-runtime/issues/242)) ([dfef42c](https://github.com/getmilpa/app-runtime/commit/dfef42c55a5a0cd8eea31323efe33886d5a81139))

## [0.100.0](https://github.com/getmilpa/app-runtime/compare/v0.99.0...v0.100.0) (2026-09-01)


### Features

* house:context — the house explains itself structurally in one call ([#240](https://github.com/getmilpa/app-runtime/issues/240)) ([b695495](https://github.com/getmilpa/app-runtime/commit/b6954959ed55a0baace1e1af7341da6b79f0ea55))

## [0.99.0](https://github.com/getmilpa/app-runtime/compare/v0.98.0...v0.99.0) (2026-09-01)


### Features

* **contract:** operation:contract — one uniform surface to read what an operation declares ([#238](https://github.com/getmilpa/app-runtime/issues/238)) ([777a511](https://github.com/getmilpa/app-runtime/commit/777a5113c9c36552851b5d68ec9efa79e5d894cf))

## [0.98.0](https://github.com/getmilpa/app-runtime/compare/v0.97.0...v0.98.0) (2026-09-01)


### ⚠ BREAKING CHANGES

* work:claim-verified — the house judges the claim, todo:done ceases to exist ([#236](https://github.com/getmilpa/app-runtime/issues/236))

### Features

* work:claim-verified — the house judges the claim, todo:done ceases to exist ([#236](https://github.com/getmilpa/app-runtime/issues/236)) ([5860ae3](https://github.com/getmilpa/app-runtime/commit/5860ae38d9759e82157ba4c980153a69ea567d8d))

## [0.97.0](https://github.com/getmilpa/app-runtime/compare/v0.96.0...v0.97.0) (2026-09-01)


### Features

* the house's tools emit structured debt observations (DebtSignal, slice 1) ([#234](https://github.com/getmilpa/app-runtime/issues/234)) ([702c27a](https://github.com/getmilpa/app-runtime/commit/702c27a443bcba3597fdd22eea912dc0cd21fa07))

## [0.96.0](https://github.com/getmilpa/app-runtime/compare/v0.95.0...v0.96.0) (2026-09-01)


### Features

* a confirmed intent claim is admissible evidence for consent, by effect tier ([#232](https://github.com/getmilpa/app-runtime/issues/232)) ([5f95f5c](https://github.com/getmilpa/app-runtime/commit/5f95f5c9bdc3223cc7b1f1bea7899a1d72382d7e))

## [0.95.0](https://github.com/getmilpa/app-runtime/compare/v0.94.1...v0.95.0) (2026-09-01)


### Features

* declare agent.contextTokens and hand the Compactor a whole-window budget ([#230](https://github.com/getmilpa/app-runtime/issues/230)) ([3c36db6](https://github.com/getmilpa/app-runtime/commit/3c36db6f00c3822d1585fde426b3301f0ff33993))

## [0.94.1](https://github.com/getmilpa/app-runtime/compare/v0.94.0...v0.94.1) (2026-09-01)


### Bug Fixes

* the signature class reads two axes, not authority alone ([#228](https://github.com/getmilpa/app-runtime/issues/228)) ([2ab48b5](https://github.com/getmilpa/app-runtime/commit/2ab48b5b5f6d56584acd345d312938dff3fc2870))

## [0.94.0](https://github.com/getmilpa/app-runtime/compare/v0.93.0...v0.94.0) (2026-09-01)


### Features

* scoped launch grants and the closure verdict on the final answer ([#226](https://github.com/getmilpa/app-runtime/issues/226)) ([4df575b](https://github.com/getmilpa/app-runtime/commit/4df575b480b041bf60dcbb8202ae756ad8b0af06))

## [0.93.0](https://github.com/getmilpa/app-runtime/compare/v0.92.0...v0.93.0) (2026-08-30)


### Features

* wire the reasoning seam — IntakeObserver lands model reasoning on the stream ([#224](https://github.com/getmilpa/app-runtime/issues/224)) ([723f67a](https://github.com/getmilpa/app-runtime/commit/723f67a8ec27ae2195cb8199d9fd1da764e75906))

## [0.92.0](https://github.com/getmilpa/app-runtime/compare/v0.91.1...v0.92.0) (2026-08-30)


### Features

* wire the lazy toolbox (agent.lazyTools) — opt-in, off by default ([#222](https://github.com/getmilpa/app-runtime/issues/222)) ([937ad91](https://github.com/getmilpa/app-runtime/commit/937ad9178801bc4cd592985e0ffee173e6fdea0d))

## [0.91.1](https://github.com/getmilpa/app-runtime/compare/v0.91.0...v0.91.1) (2026-08-30)


### Bug Fixes

* window-aware compaction — pass a token budget to the Compactor ([#220](https://github.com/getmilpa/app-runtime/issues/220)) ([8f1c1fb](https://github.com/getmilpa/app-runtime/commit/8f1c1fbd139e979a14d67748f47fd5e93fb124d5))

## [0.91.0](https://github.com/getmilpa/app-runtime/compare/v0.90.0...v0.91.0) (2026-08-30)


### Features

* skills, the specialist organization, English prompt, and marketplace registration ([bf34a8e](https://github.com/getmilpa/app-runtime/commit/bf34a8ec512997bfe22fbae25aa5d2b504fc5284))
* skills, the specialist organization, English prompt, and marketplace registration ([2e92a50](https://github.com/getmilpa/app-runtime/commit/2e92a504a96118c11982d23f73cc8b96b19e1f3f))

## [0.90.0](https://github.com/getmilpa/app-runtime/compare/v0.89.0...v0.90.0) (2026-08-29)


### Features

* compose declared screens out of many components (layout screens) ([cf88f6b](https://github.com/getmilpa/app-runtime/commit/cf88f6b2828715d7be6fe4d395b2bd2136fc39a4))
* composite layout screens with coordinated, server-authoritative shared state ([29fb611](https://github.com/getmilpa/app-runtime/commit/29fb611efac076b7f39e02beb1bb60badd3ac038))
* layout state — one truth shared between a layout's children, server-authoritative ([0674271](https://github.com/getmilpa/app-runtime/commit/06742716eb67c6b9ef6a1a19ff57825a454022d5))
* round-trip actions on a composite screen's children ([10cdf56](https://github.com/getmilpa/app-runtime/commit/10cdf56a6912361c1d0d450fce41b5eb3716225b))

## [0.89.0](https://github.com/getmilpa/app-runtime/compare/v0.88.0...v0.89.0) (2026-08-29)


### Features

* add screen:list and screen:forget to the live screen capability ([8eb1ced](https://github.com/getmilpa/app-runtime/commit/8eb1ceda9ad0f21e0994abcd35741e4fe51fba4f))
* chain the declared-screens provider behind the app's own ([1ff04fa](https://github.com/getmilpa/app-runtime/commit/1ff04fab238e639ec5789de6e088afc44b14daa1))
* dispatch live page rendering by component type; serve state-machine ([def6367](https://github.com/getmilpa/app-runtime/commit/def636731884687d8e79828ed80f06a54d82d56b))
* graduate screen:declare — runtime-declared live screens across all SDK families ([dd7fe35](https://github.com/getmilpa/app-runtime/commit/dd7fe3512295dbd421837d55b339b50bda85eb0a))
* graduate screen:declare into a cohesive LivePlugin capability ([5360052](https://github.com/getmilpa/app-runtime/commit/5360052b70df63902137ddc57b1c4e885ee324ba))
* serve autocomplete screens — the data source is the declaration ([217c2e1](https://github.com/getmilpa/app-runtime/commit/217c2e1091f6b6c94b3768c89406e4bac42803ed))
* serve the Form family (input/textarea/select/checkbox) as declared screens ([4c39c4e](https://github.com/getmilpa/app-runtime/commit/4c39c4edb7f4a4afae9ba0197a23153046ee3aef))
* typed screen declarations (data-table + metric-card), served by type ([20d3514](https://github.com/getmilpa/app-runtime/commit/20d35148d7f1024e8df834cdb1b66db0db13796c))


### Bug Fixes

* boot against an older live-web without StateMachineHtmlRenderer ([c070c57](https://github.com/getmilpa/app-runtime/commit/c070c57139f9e01566c5b7c5c28e08219cdb84d5))
* satisfy PHPStan on the new live surfaces (variadic [@param](https://github.com/param), list key types, redundant guards) ([8b72cf9](https://github.com/getmilpa/app-runtime/commit/8b72cf93f05a91f43c850e82e86bd1a59b129f8d))

## [0.88.0](https://github.com/getmilpa/app-runtime/compare/v0.87.0...v0.88.0) (2026-08-28)


### Features

* passkey registration over HTTP — register the credential, enroll to recognize it ([#209](https://github.com/getmilpa/app-runtime/issues/209)) ([c77b07a](https://github.com/getmilpa/app-runtime/commit/c77b07a702c562c48e92c5a12a2d9dfb54032d51))

## [0.87.0](https://github.com/getmilpa/app-runtime/compare/v0.86.1...v0.87.0) (2026-08-28)


### Features

* PasskeyPlugin — the HTTP door of a passkey login, where the two surfaces converge ([#207](https://github.com/getmilpa/app-runtime/issues/207)) ([25117ab](https://github.com/getmilpa/app-runtime/commit/25117ab9fd3b7fd7e72cf1699d4549a5ca328a26))

## [0.86.1](https://github.com/getmilpa/app-runtime/compare/v0.86.0...v0.86.1) (2026-08-28)


### Bug Fixes

* build identity from standing enrollments, so a bootstrapped key is admitted ([#205](https://github.com/getmilpa/app-runtime/issues/205)) ([bb5a3e0](https://github.com/getmilpa/app-runtime/commit/bb5a3e02be8576edb98f2c75aed69af01ce33ca8))

## [0.86.0](https://github.com/getmilpa/app-runtime/compare/v0.85.0...v0.86.0) (2026-08-28)


### Features

* session:owner — the read half of identity, produced live ([#203](https://github.com/getmilpa/app-runtime/issues/203)) ([f49605f](https://github.com/getmilpa/app-runtime/commit/f49605f804fdae5b50f34d23698c6658aa0f45f3))

## [0.85.0](https://github.com/getmilpa/app-runtime/compare/v0.84.0...v0.85.0) (2026-08-28)


### Features

* identity lifecycle — revocation and first-run bootstrap ([#201](https://github.com/getmilpa/app-runtime/issues/201)) ([bd34526](https://github.com/getmilpa/app-runtime/commit/bd345266ee4bdd536ed91e04ed810ccfb390d39c))

## [0.84.0](https://github.com/getmilpa/app-runtime/compare/v0.83.0...v0.84.0) (2026-08-28)


### Features

* admission exists when there is a root OR a policy, not only a policy ([#199](https://github.com/getmilpa/app-runtime/issues/199)) ([bb9cc81](https://github.com/getmilpa/app-runtime/commit/bb9cc8163780efd9f50789bd3ec1e8e1ace6ee60))

## [0.83.0](https://github.com/getmilpa/app-runtime/compare/v0.82.0...v0.83.0) (2026-08-28)


### Features

* governed identity:enroll and the model_returned usage bridge ([#197](https://github.com/getmilpa/app-runtime/issues/197)) ([d82fda0](https://github.com/getmilpa/app-runtime/commit/d82fda06fefb9f7c9bd1fe70ed17093eb21d27d1))

## [0.82.0](https://github.com/getmilpa/app-runtime/compare/v0.81.0...v0.82.0) (2026-08-27)


### Features

* **board:** the board's design asset-base is configurable — CDN by default, local for offline ([#195](https://github.com/getmilpa/app-runtime/issues/195)) ([e825bdb](https://github.com/getmilpa/app-runtime/commit/e825bdb56a4a8748f3d7f277b650bc5fed1474c1))

## [0.81.0](https://github.com/getmilpa/app-runtime/compare/v0.80.0...v0.81.0) (2026-08-27)


### ⚠ BREAKING CHANGES

* milpa/agent is optional again — a tiny app stopped being tiny ([#193](https://github.com/getmilpa/app-runtime/issues/193))

### Bug Fixes

* milpa/agent is optional again — a tiny app stopped being tiny ([#193](https://github.com/getmilpa/app-runtime/issues/193)) ([71f223d](https://github.com/getmilpa/app-runtime/commit/71f223dbe47481ab64ffece9c3903e18b16a35b2))

## [0.80.0](https://github.com/getmilpa/app-runtime/compare/v0.79.0...v0.80.0) (2026-08-27)


### Features

* **live:** register the StateMachine component in the shipped default (requires milpa/live &gt;=0.6) ([#191](https://github.com/getmilpa/app-runtime/issues/191)) ([de8acfc](https://github.com/getmilpa/app-runtime/commit/de8acfcdd74019e3890fdc45928f9dd5dce0fae8))

## [0.79.0](https://github.com/getmilpa/app-runtime/compare/v0.78.0...v0.79.0) (2026-08-27)


### Features

* **live:** ship the interactive render path GET {route}/page bound to the request's actor ([#189](https://github.com/getmilpa/app-runtime/issues/189)) ([24df384](https://github.com/getmilpa/app-runtime/commit/24df384a4cb71714fcfb082d9f979408386d3e7b))

## [0.78.0](https://github.com/getmilpa/app-runtime/compare/v0.77.0...v0.78.0) (2026-08-27)


### Features

* **live:** LiveRender::contextForRequest binds the request's verified actor as the state owner ([#187](https://github.com/getmilpa/app-runtime/issues/187)) ([75e6131](https://github.com/getmilpa/app-runtime/commit/75e6131fff6086eeb120d104fdb8b6092962696c))

## [0.77.0](https://github.com/getmilpa/app-runtime/compare/v0.76.0...v0.77.0) (2026-08-26)


### Features

* **web:** a live action needs an actor — the door refuses an anonymous POST /live before the endpoint ([#185](https://github.com/getmilpa/app-runtime/issues/185)) ([ac69bf3](https://github.com/getmilpa/app-runtime/commit/ac69bf3a52af54e192ed832ac2deb0937a42024c))

## [0.76.0](https://github.com/getmilpa/app-runtime/compare/v0.75.0...v0.76.0) (2026-08-26)


### Features

* **web:** the live loop closes — LivePlugin mounts the endpoint and serves the runtimes, with the verified actor as the principal ([#183](https://github.com/getmilpa/app-runtime/issues/183)) ([050843a](https://github.com/getmilpa/app-runtime/commit/050843a18dfa656d8ac7428d30829a44f4f3ea64))

## [0.75.0](https://github.com/getmilpa/app-runtime/compare/v0.74.0...v0.75.0) (2026-08-26)


### Features

* **web:** exposing a session read over HTTP does not grant the right to read it — session reads declare who may, the board's second door is judged, and the page reads with identity ([#181](https://github.com/getmilpa/app-runtime/issues/181)) ([f65e0c5](https://github.com/getmilpa/app-runtime/commit/f65e0c5b7c15f4d7ab8bc8a7075b35183aa887df))

## [0.74.0](https://github.com/getmilpa/app-runtime/compare/v0.73.1...v0.74.0) (2026-08-26)


### Features

* **agent:** a promotion's subject comes from the diff — the trial workspace attests it, and a tightened subject grant finally bites ([#179](https://github.com/getmilpa/app-runtime/issues/179)) ([069d7f5](https://github.com/getmilpa/app-runtime/commit/069d7f51a6e24dd0b8c6c43121af69d06abf82a4))

## [0.73.1](https://github.com/getmilpa/app-runtime/compare/v0.73.0...v0.73.1) (2026-08-26)


### Bug Fixes

* **agent:** a deny is not a pause — an UNJUDGEABLE refusal closes the sequence instead of persisting a resumable pause ([#177](https://github.com/getmilpa/app-runtime/issues/177)) ([dbde5c2](https://github.com/getmilpa/app-runtime/commit/dbde5c29cd66c234168298163b6dd54a3b0068d3))

## [0.73.0](https://github.com/getmilpa/app-runtime/compare/v0.72.0...v0.73.0) (2026-08-26)


### Features

* **recipe:** recipe:apply expands a declaration into a governed sequence ([#175](https://github.com/getmilpa/app-runtime/issues/175)) ([60360cd](https://github.com/getmilpa/app-runtime/commit/60360cd1e943db5d3d8f9c3158b3edc2ceabeeda))

## [0.72.0](https://github.com/getmilpa/app-runtime/compare/v0.71.0...v0.72.0) (2026-08-25)


### Features

* **agent:** rehydrate a sequence cursor from a persisted declaration ([#173](https://github.com/getmilpa/app-runtime/issues/173)) ([7040e5e](https://github.com/getmilpa/app-runtime/commit/7040e5ec92e1a777e0340ca6cbf97b044350f8e7))

## [0.71.0](https://github.com/getmilpa/app-runtime/compare/v0.70.0...v0.71.0) (2026-08-25)


### Features

* **agent:** a governed sequence resumes after a consent pause without propagating authority ([#171](https://github.com/getmilpa/app-runtime/issues/171)) ([0562c05](https://github.com/getmilpa/app-runtime/commit/0562c050ea81861fd5e08b6183ecf277fc44cfd9))

## [0.70.0](https://github.com/getmilpa/app-runtime/compare/v0.69.1...v0.70.0) (2026-08-25)


### Features

* **agent:** GovernedSequenceRunner — a declared sequence through the one governed pipeline ([#169](https://github.com/getmilpa/app-runtime/issues/169)) ([4b4850d](https://github.com/getmilpa/app-runtime/commit/4b4850df3d87847a5cdb9d4a5d38857c5797e841))

## [0.69.1](https://github.com/getmilpa/app-runtime/compare/v0.69.0...v0.69.1) (2026-08-25)


### Bug Fixes

* **chat:** the board yields to the input bar on a tiny terminal ([#167](https://github.com/getmilpa/app-runtime/issues/167)) ([a7e651c](https://github.com/getmilpa/app-runtime/commit/a7e651c8d1b25adc089566fb45b8b5dbbcab2cb9))

## [0.69.0](https://github.com/getmilpa/app-runtime/compare/v0.68.0...v0.69.0) (2026-08-25)


### Features

* **chat:** reserve the input bar and stream honest per-chunk progress ([#165](https://github.com/getmilpa/app-runtime/issues/165)) ([87ea6f8](https://github.com/getmilpa/app-runtime/commit/87ea6f886b65f36c5ae4efe60a22e13a9d1fddd9))

## [0.68.0](https://github.com/getmilpa/app-runtime/compare/v0.67.0...v0.68.0) (2026-08-24)


### Features

* **chat:** the structural counter «sí, pero…» in the terminal gate ([#163](https://github.com/getmilpa/app-runtime/issues/163)) ([9bb6fe6](https://github.com/getmilpa/app-runtime/commit/9bb6fe670cbdfd1ad71ea9a0b85f8b89c56a1008))

## [0.67.0](https://github.com/getmilpa/app-runtime/compare/v0.66.0...v0.67.0) (2026-08-24)


### Features

* **chat:** the board lives in the chat, painted by the one Live component ([#161](https://github.com/getmilpa/app-runtime/issues/161)) ([ad7a74c](https://github.com/getmilpa/app-runtime/commit/ad7a74ce04fbfb3ce6cb383bfb64223e959db6b5))

## [0.66.0](https://github.com/getmilpa/app-runtime/compare/v0.65.0...v0.66.0) (2026-08-24)


### Features

* **board:** the web host serves the board from the one Live component ([#159](https://github.com/getmilpa/app-runtime/issues/159)) ([0866cff](https://github.com/getmilpa/app-runtime/commit/0866cff3ec0dfcb499fce670220ee8e0b56f82fb))

## [0.65.0](https://github.com/getmilpa/app-runtime/compare/v0.64.1...v0.65.0) (2026-08-24)


### Features

* **board:** the agent board as one Live component rendered to two hosts ([#157](https://github.com/getmilpa/app-runtime/issues/157)) ([ffaf5eb](https://github.com/getmilpa/app-runtime/commit/ffaf5eb867e1fe02ffc9313f02efb993241a9dd8))

## [0.64.1](https://github.com/getmilpa/app-runtime/compare/v0.64.0...v0.64.1) (2026-08-24)


### Bug Fixes

* **chat:** surfaces compose into a fan-out, they do not collide on the channel ([#155](https://github.com/getmilpa/app-runtime/issues/155)) ([60f2ec3](https://github.com/getmilpa/app-runtime/commit/60f2ec36df72087564953268b6cd193b4857c3eb))

## [0.64.0](https://github.com/getmilpa/app-runtime/compare/v0.63.0...v0.64.0) (2026-08-24)


### Features

* **web:** a Surface defers its store to the operation layer, not boot() ([#153](https://github.com/getmilpa/app-runtime/issues/153)) ([49b8a46](https://github.com/getmilpa/app-runtime/commit/49b8a462c8ae60d1d4e03fb2fca2d765bb84db26))

## [0.63.0](https://github.com/getmilpa/app-runtime/compare/v0.62.0...v0.63.0) (2026-08-24)


### Features

* **realtime:** a browser-live WebSocket transport — a different live protocol, still by config ([#151](https://github.com/getmilpa/app-runtime/issues/151)) ([a20b184](https://github.com/getmilpa/app-runtime/commit/a20b1849154a4586acbd2a3e2ef7f07d3657663f))

## [0.62.0](https://github.com/getmilpa/app-runtime/compare/v0.61.0...v0.62.0) (2026-08-24)


### Features

* **realtime:** a second transport proves RealtimeStreamFactory is a primitive, not Mercure in disguise ([#149](https://github.com/getmilpa/app-runtime/issues/149)) ([38cd204](https://github.com/getmilpa/app-runtime/commit/38cd2048daffd6e9882abcc39f4345aaa3f05018))

## [0.61.0](https://github.com/getmilpa/app-runtime/compare/v0.60.0...v0.61.0) (2026-08-24)


### Features

* **realtime:** a realtime Surface gets its SurfaceBroadcaster by configuration, not by editing boot.php ([#147](https://github.com/getmilpa/app-runtime/issues/147)) ([6891120](https://github.com/getmilpa/app-runtime/commit/68911202934d465ca20a202fd3526a85e0ff68ff))

## [0.60.0](https://github.com/getmilpa/app-runtime/compare/v0.59.1...v0.60.0) (2026-08-24)


### Features

* **board:** the board is a declared Surface served by the framework, not a hand-made front controller ([#145](https://github.com/getmilpa/app-runtime/issues/145)) ([761e7c5](https://github.com/getmilpa/app-runtime/commit/761e7c516b480bb3f7d729f6984087de9ff061e9))

## [0.59.1](https://github.com/getmilpa/app-runtime/compare/v0.59.0...v0.59.1) (2026-08-24)


### Bug Fixes

* **board:** the board column follows the card's derived doing/done status, not a positional guess ([#143](https://github.com/getmilpa/app-runtime/issues/143)) ([dc17b3f](https://github.com/getmilpa/app-runtime/commit/dc17b3ffc2623db9e1929e5a81d2e2b34bb95e5b))

## [0.59.0](https://github.com/getmilpa/app-runtime/compare/v0.58.0...v0.59.0) (2026-08-24)


### Features

* **board:** the human board shows the agent's real work as per-turn cards, not only its todos ([#141](https://github.com/getmilpa/app-runtime/issues/141)) ([f4c65fa](https://github.com/getmilpa/app-runtime/commit/f4c65fabe8f163b1cb4c242d8ca7dc425441538f))

## [0.58.0](https://github.com/getmilpa/app-runtime/compare/v0.57.0...v0.58.0) (2026-08-22)


### Features

* **trial:** sandbox:undo reverses a promotion from the pre-image it kept ([#139](https://github.com/getmilpa/app-runtime/issues/139)) ([35ed4e7](https://github.com/getmilpa/app-runtime/commit/35ed4e728c5f4d9265c697d9bd92416e0af7c53b))

## [0.57.0](https://github.com/getmilpa/app-runtime/compare/v0.56.0...v0.57.0) (2026-08-22)


### Features

* agent.trialWorkspace is ON by default — the house errs first on disposable ground (decisions/0072) ([#137](https://github.com/getmilpa/app-runtime/issues/137)) ([2b0859c](https://github.com/getmilpa/app-runtime/commit/2b0859cc8d8db8532be7a9fb944414520d9137f0))

## [0.56.0](https://github.com/getmilpa/app-runtime/compare/v0.55.0...v0.56.0) (2026-08-21)


### Features

* the promotion gate defaults to decline and a rejected promotion discards its trial (decisions/0071) ([#135](https://github.com/getmilpa/app-runtime/issues/135)) ([c48b97e](https://github.com/getmilpa/app-runtime/commit/c48b97e388b237127b9deb907c2d1421478cfd8f))

## [0.55.0](https://github.com/getmilpa/app-runtime/compare/v0.54.0...v0.55.0) (2026-08-21)


### Features

* the trial has a lifecycle — promote collapses it, and undecided trials are count-capped (decisions/0071) ([#133](https://github.com/getmilpa/app-runtime/issues/133)) ([854c7e2](https://github.com/getmilpa/app-runtime/commit/854c7e215d7d34e183364c68d54580784ab7e407))

## [0.54.0](https://github.com/getmilpa/app-runtime/compare/v0.53.0...v0.54.0) (2026-08-21)


### Features

* the trial binds vendor read-only instead of copying it — the flip's blocker, removed (decisions/0070) ([#131](https://github.com/getmilpa/app-runtime/issues/131)) ([87f8d84](https://github.com/getmilpa/app-runtime/commit/87f8d845cd3408494a52126568fd44e268d760b6))

## [0.53.0](https://github.com/getmilpa/app-runtime/compare/v0.52.0...v0.53.0) (2026-08-21)


### Features

* a trial result tells the agent it ran in a trial and how to apply it; the gate records the promotion ([#129](https://github.com/getmilpa/app-runtime/issues/129)) ([6069326](https://github.com/getmilpa/app-runtime/commit/6069326f52c35cbf563340acd029ac00cfb44195))

## [0.52.0](https://github.com/getmilpa/app-runtime/compare/v0.51.0...v0.52.0) (2026-08-21)


### Features

* a promotion pause shows the trial's diff, so the human authorises what enters seeing it ([#127](https://github.com/getmilpa/app-runtime/issues/127)) ([278a4e9](https://github.com/getmilpa/app-runtime/commit/278a4e9e4c19fb905764821164144919f3bfc9da))

## [0.51.0](https://github.com/getmilpa/app-runtime/compare/v0.50.0...v0.51.0) (2026-08-21)


### Features

* a confinable mutation is rehearsed in a disposable trial workspace before it may touch the house ([#125](https://github.com/getmilpa/app-runtime/issues/125)) ([77c48ad](https://github.com/getmilpa/app-runtime/commit/77c48ad1ba0b8ba406ca7be45104c541bafcad18))

## [0.50.0](https://github.com/getmilpa/app-runtime/compare/v0.49.1...v0.50.0) (2026-08-21)


### Features

* a structural counter is adjudicated at the gate as a meet-bounded envelope ([dce7640](https://github.com/getmilpa/app-runtime/commit/dce764019c12c52b21b870f4157cc9ab3d00f663))
* a structural counter is adjudicated at the gate as a meet-bounded envelope ([7c08ac3](https://github.com/getmilpa/app-runtime/commit/7c08ac32f64c27297b12c2349e723d913fe97297))

## [0.49.1](https://github.com/getmilpa/app-runtime/compare/v0.49.0...v0.49.1) (2026-08-20)


### Bug Fixes

* a counter resumes neutrally, so the agent re-proposes the counter not the original ([36d86e2](https://github.com/getmilpa/app-runtime/commit/36d86e273239003312d45e9f592bc607888576a6))
* a counter resumes neutrally, so the agent re-proposes the counter, not the original ([e702f08](https://github.com/getmilpa/app-runtime/commit/e702f08debe4ac2f6f459d5b14a022dc22d5e605))

## [0.49.0](https://github.com/getmilpa/app-runtime/compare/v0.48.3...v0.49.0) (2026-08-20)


### Features

* the human can COUNTER a gate, not only refuse it ([e7ec354](https://github.com/getmilpa/app-runtime/commit/e7ec35400f89e8077da7a9557c5f9c8f7aa8a96e))
* the human can COUNTER a gate, not only refuse it ([ee0fdbb](https://github.com/getmilpa/app-runtime/commit/ee0fdbb2ea63ec125d38a77ce6cfcd952659eff2))

## [0.48.3](https://github.com/getmilpa/app-runtime/compare/v0.48.2...v0.48.3) (2026-08-20)


### Bug Fixes

* the /sessions selector and --continue read the log once, not once per session ([35d2db8](https://github.com/getmilpa/app-runtime/commit/35d2db81d14361521cb53d5f796def000e17a151))
* the /sessions selector reads the log once, not once per session ([705ce99](https://github.com/getmilpa/app-runtime/commit/705ce999b72a3a289c4ac9c4821506297d3cab5f))

## [0.48.2](https://github.com/getmilpa/app-runtime/compare/v0.48.1...v0.48.2) (2026-08-19)


### Bug Fixes

* listing sessions reads the log once, not once per session ([14ad0ad](https://github.com/getmilpa/app-runtime/commit/14ad0adf6934569b2dcde9aef5a55a114cc36af3))
* listing sessions reads the log once, not once per session ([53a2d45](https://github.com/getmilpa/app-runtime/commit/53a2d45a2a4f40ee0739c6b51b80a06378bad686))

## [0.48.1](https://github.com/getmilpa/app-runtime/compare/v0.48.0...v0.48.1) (2026-08-19)


### Bug Fixes

* the main agent gate gets the policy and identity, not only the child ([#112](https://github.com/getmilpa/app-runtime/issues/112)) ([2e7053e](https://github.com/getmilpa/app-runtime/commit/2e7053eff4a27d42e90f39d77939f08b4f017ca8))

## [0.48.0](https://github.com/getmilpa/app-runtime/compare/v0.47.0...v0.48.0) (2026-08-19)


### Features

* the gate records the composition receipt when it lowers a ceiling ([#110](https://github.com/getmilpa/app-runtime/issues/110)) ([c66393a](https://github.com/getmilpa/app-runtime/commit/c66393a3cfa1b98a6adaab2c4073a73c29c755b0))

## [0.47.0](https://github.com/getmilpa/app-runtime/compare/v0.46.0...v0.47.0) (2026-08-19)


### Features

* the agent's gate decides by the composed ceiling, not by the flag ([#108](https://github.com/getmilpa/app-runtime/issues/108)) ([bcdb16e](https://github.com/getmilpa/app-runtime/commit/bcdb16e96af11edbd1440ef1d7f484b73088765b))

## [0.46.0](https://github.com/getmilpa/app-runtime/compare/v0.45.0...v0.46.0) (2026-08-18)


### Features

* session:own stores the signed owner, and the admission re-verifies it live ([#106](https://github.com/getmilpa/app-runtime/issues/106)) ([1922aef](https://github.com/getmilpa/app-runtime/commit/1922aefa4b993ac44f11b311991fac72b845fac6))

## [0.45.0](https://github.com/getmilpa/app-runtime/compare/v0.44.1...v0.45.0) (2026-08-18)


### ⚠ BREAKING CHANGES

* `capabilities:enable --dry-run` no longer runs without consent. Add `--sign`. The descent that granted the exemption was switched off in v0.44.1 because no instrument could verify its claim about the network (greenhouse decisions/0049).

### Bug Fixes

* state that --dry-run needs a signature ([#104](https://github.com/getmilpa/app-runtime/issues/104)) ([b4b2d3b](https://github.com/getmilpa/app-runtime/commit/b4b2d3b97d9548c3fb3c1ead66c3f0f622bafc3f))

## [0.44.1](https://github.com/getmilpa/app-runtime/compare/v0.44.0...v0.44.1) (2026-08-18)


### Bug Fixes

* switch off the descent whose envelope cannot hold it up ([#102](https://github.com/getmilpa/app-runtime/issues/102)) ([ff7a89d](https://github.com/getmilpa/app-runtime/commit/ff7a89dc303256dfa99fa2dc6f1dd0c0a76147d5))

## [0.44.0](https://github.com/getmilpa/app-runtime/compare/v0.43.1...v0.44.0) (2026-08-18)


### Features

* record declared session window classes ([#100](https://github.com/getmilpa/app-runtime/issues/100)) ([8baa34d](https://github.com/getmilpa/app-runtime/commit/8baa34d8b96bd2d500be83f2ef891a2136a7387d))

## [0.43.1](https://github.com/getmilpa/app-runtime/compare/v0.43.0...v0.43.1) (2026-08-18)


### Bug Fixes

* preserve declared config value types ([#98](https://github.com/getmilpa/app-runtime/issues/98)) ([9e39986](https://github.com/getmilpa/app-runtime/commit/9e399864963bc6d02eb3cb7f64f39fbdf31b2db4))

## [0.43.0](https://github.com/getmilpa/app-runtime/compare/v0.42.1...v0.43.0) (2026-08-17)


### Features

* expose catalogue effect declarations ([#96](https://github.com/getmilpa/app-runtime/issues/96)) ([78ba831](https://github.com/getmilpa/app-runtime/commit/78ba83184881ca660b9ccf162251729f1b055eda))


### Bug Fixes

* an effect's authority comes from the grant, not from the path it took ([#95](https://github.com/getmilpa/app-runtime/issues/95)) ([37ad92c](https://github.com/getmilpa/app-runtime/commit/37ad92ce2a8cdf42db73def5fae318316b8b4f4b))

## [0.42.1](https://github.com/getmilpa/app-runtime/compare/v0.42.0...v0.42.1) (2026-08-17)


### Bug Fixes

* compaction reads the key the app declares, not the library's parameter name ([#93](https://github.com/getmilpa/app-runtime/issues/93)) ([fc7d8ea](https://github.com/getmilpa/app-runtime/commit/fc7d8eaa38e2ca381cc05c93ff78cda4d298ee83))

## [0.42.0](https://github.com/getmilpa/app-runtime/compare/v0.41.1...v0.42.0) (2026-08-17)


### Features

* declare who ran the effect, and stop letting the reader own the authority ([#91](https://github.com/getmilpa/app-runtime/issues/91)) ([0c8684f](https://github.com/getmilpa/app-runtime/commit/0c8684f505bdf5e477d1d80930b01b98f81ff1b4))

## [0.20.0](https://github.com/getmilpa/app-runtime/releases/tag/v0.20.0) (2026-08-12)

**`AgentKeyScan`: what an agent configuration key looks like, defined once.**

The rule was written twice and the two copies disagreed — the only way this defect ever shows up. Greenhouse `evidence/0158` planted a key beginning with a digit and the narrower copy did not see it: a rail meant to remove a blind spot had one.

The pattern now lives in one constant and the sweep in one method. This package's staleness rail calls it, and so does the greenhouse's family-wide rail, which reads the class out of a cattle app's vendor tree.

## [0.19.0](https://github.com/getmilpa/app-runtime/releases/tag/v0.19.0) (2026-08-12)

**`config` says which keys exist.**

The code reads seventeen agent keys, the template's comment documents four, and a newborn app ships two — neither of them the agent's. `config` now names every key with its type and what it decides.

A hand-written catalogue with nothing confronting it is the same debt better dressed, so the declaration is checked against the `Config::get('agent.*')` call sites derived from this package's own source, in **both** directions: a key read and undeclared teaches nobody, and a key declared and never read is a knob that does not exist.

**An unknown key is reported and still written.** This runtime speaks only for its own keys — a plugin declares its own — so refusing would break a legitimate app to punish a typo. The write is already governed by consent; what was missing is not another lock but the caller knowing what exists.

## [0.18.0](https://github.com/getmilpa/app-runtime/releases/tag/v0.18.0) (2026-08-12)

**The borrowed ceiling is derived from the real catalogue.**

A provider is built in order to *produce* the catalogue, so when it declares its operations the catalogue does not exist yet. `ConfigOperations` received nothing, borrowed from an empty catalogue, and GOV-05 made that the maximum of every axis — safe, and derived from nothing.

`Operations::all()` now runs a second pass once the catalogue is complete, handing it to whoever declares the new `CatalogueBorrower`. What a borrower is handed **excludes its own operations**: folding a borrower into its own loan is a fixed point that returns the maximum.

The loan is **joined** with what the act intrinsically does rather than substituted for it. A mild app lends a mild ceiling, and a ceiling below the act itself is a contradiction `Operation` refuses — `config:set` writes a file and cannot carry `Mutation::None`. Joining also keeps the loan monotone: it can only raise a ceiling, never excuse it.

This does not change whether `config:set` asks for consent. What changes is the honesty of the number — a derived ceiling drops when the app is milder, and a conservative one never drops.

## [0.17.1](https://github.com/getmilpa/app-runtime/releases/tag/v0.17.1) (2026-08-12)

`ConfigOperations` is registrable in `config/operations.php`.

The dispatcher builds each provider by handing it the container, and v0.17.0 declared `__construct(?string $root)` — so the registered path raised a TypeError. The failure is not a bad ceiling: **the whole catalogue stops building**, and the app loses every command it has.

It now declares no constructor, like `CapabilityOperations` and `FoundationOperations`; the seams move to `ConfigOperations::para()`. The regression test passes a container on purpose, because building the provider bare would pass while the registered path still raised.

## [0.17.0](https://github.com/getmilpa/app-runtime/releases/tag/v0.17.0) (2026-08-12)

**Agent configuration as a governed operation.**

`config` reads what the app runs on and names the keys two files declare at once. `config:set` writes one key through the governed path instead of a hand edit of `config/app.php`.

Writing carries a **borrowed ceiling**: the heaviest thing the criterion it edits can permit, because whoever edits the judge does not weigh less than what the judge governs (greenhouse `decisions/0027`). The number is derived from the catalogue rather than written by hand, so it moves when the catalogue moves instead of going stale in a constant.

Told nothing, it borrows from an empty catalogue — which GOV-05 makes the maximum of every dimension, so an instance that knows nothing asks for consent rather than skipping it.

## [0.16.1](https://github.com/getmilpa/app-runtime/releases/tag/v0.16.1) (2026-08-12)

Accepts `milpa/console ^0.9`, which resolves an operation's ceiling for the **call** rather than for the operation in the abstract — the change that makes the descent declared here on `capabilities:enable` actually take effect.

## [0.16.0](https://github.com/getmilpa/app-runtime/releases/tag/v0.16.0) (2026-08-12)

**`capabilities:enable` declares that its rehearsal does not weigh like the install.**

Wiring S2 (`console v0.8.0`) made `capabilities:enable --dry-run --json` ask for consent, and the prompt landed where JSON was expected. S2 judges the *operation*, not the *invocation* — a rehearsal carried the same ceiling as the real thing.

`command v0.8.0` adds the descent field for exactly this, and this is the first declaration:

```
dry_run=true → Mutation::None · Externality::None · Reversibility::Guaranteed · Authority::Read · Subject::None
```

Both halves of the reason are measurements, not adjectives: it leaves the disk untouched, and it succeeds inside an empty network namespace on a cold cache where the real install fails. That second one is why `Externality` comes down too — without it only `Mutation` could have, and the rehearsal would still ask permission over an axis nobody had checked.

Also accepts `milpa/command ^0.8`.

## [0.15.2](https://github.com/getmilpa/app-runtime/compare/v0.15.1...v0.15.2) (2026-08-12)


### Bug Fixes

* accept milpa/console ^0.8 so the wired S2 reaches an app ([#33](https://github.com/getmilpa/app-runtime/issues/33)) ([4b9ff7c](https://github.com/getmilpa/app-runtime/commit/4b9ff7cfd9e3ec1fdbc737cd7bf876a9da6bfc1c))

## [0.15.1](https://github.com/getmilpa/app-runtime/compare/v0.15.0...v0.15.1) (2026-08-12)


### Bug Fixes

* the catalogue declares its own ceiling ([#31](https://github.com/getmilpa/app-runtime/issues/31)) ([a838a2e](https://github.com/getmilpa/app-runtime/commit/a838a2ef074578fc53f34ccedad50e42a8d6994a))

## [0.15.0](https://github.com/getmilpa/app-runtime/compare/v0.14.0...v0.15.0) (2026-08-12)


### Features

* derive the borrowed ceiling of whoever edits the judge's criterion ([#29](https://github.com/getmilpa/app-runtime/issues/29)) ([ad7f51c](https://github.com/getmilpa/app-runtime/commit/ad7f51ca9ea97235f60aa9277bb7a029ab6e86ed))

## [0.14.0](https://github.com/getmilpa/app-runtime/compare/v0.13.0...v0.14.0) (2026-08-12)


### Features

* doctor names the keys both files declare ([#27](https://github.com/getmilpa/app-runtime/issues/27)) ([e658dbb](https://github.com/getmilpa/app-runtime/commit/e658dbb3d287af1bdbbf8e23e1df313a40995c39))

## [0.13.0](https://github.com/getmilpa/app-runtime/compare/v0.12.4...v0.13.0) (2026-08-12)


### Features

* what the machine wrote lays over what the human wrote ([#25](https://github.com/getmilpa/app-runtime/issues/25)) ([668202c](https://github.com/getmilpa/app-runtime/commit/668202c7911d1136f89e9ca87338165f698a0e76))

## [0.12.4](https://github.com/getmilpa/app-runtime/compare/v0.12.3...v0.12.4) (2026-08-12)


### Bug Fixes

* accept milpa/plugin ^0.11 so framework can reach it ([#23](https://github.com/getmilpa/app-runtime/issues/23)) ([94f0f99](https://github.com/getmilpa/app-runtime/commit/94f0f99fd001c9fc04955884c5b556f41fddf939))

## [0.12.3](https://github.com/getmilpa/app-runtime/compare/v0.12.2...v0.12.3) (2026-08-12)


### Bug Fixes

* a name the catalogue does not carry leaves a failing status ([#21](https://github.com/getmilpa/app-runtime/issues/21)) ([27f90ee](https://github.com/getmilpa/app-runtime/commit/27f90eebb0928d209617604dcf655d7643e9a6c5))

## [0.12.2](https://github.com/getmilpa/app-runtime/compare/v0.12.1...v0.12.2) (2026-08-11)


### Bug Fixes

* require milpa/command ^0.7, the only range this package can run in ([#19](https://github.com/getmilpa/app-runtime/issues/19)) ([0cc4756](https://github.com/getmilpa/app-runtime/commit/0cc47565cd1562c0165ac0a6942ae3081ba9d8e1))

## [0.12.1](https://github.com/getmilpa/app-runtime/compare/v0.12.0...v0.12.1) (2026-08-11)


### Bug Fixes

* the withdrawal list asks the projector for names instead of copying its rule ([#17](https://github.com/getmilpa/app-runtime/issues/17)) ([7780b6c](https://github.com/getmilpa/app-runtime/commit/7780b6c2b9d42082c6a0fc703f431e5f1d180013))

## [0.12.0](https://github.com/getmilpa/app-runtime/compare/v0.11.1...v0.12.0) (2026-08-09)


### Features

* **effect:** every operation here declares what its change is made of ([616e224](https://github.com/getmilpa/app-runtime/commit/616e2247321d261e45da9e2cd577914b7a9db9a5))

## [0.11.1](https://github.com/getmilpa/app-runtime/compare/v0.11.0...v0.11.1) (2026-08-09)


### Bug Fixes

* **deps:** reach milpa/command ^0.7, where the effect ceiling grew its fifth dimension ([6b5969a](https://github.com/getmilpa/app-runtime/commit/6b5969a307e11d6d7238abf4fe53c2e139061e96))

## [0.11.0](https://github.com/getmilpa/app-runtime/compare/v0.10.0...v0.11.0) (2026-08-09)


### Features

* capabilities and sessions publish what they return, so a caller can chain without guessing ([18aa9ee](https://github.com/getmilpa/app-runtime/commit/18aa9ee98c0a9a4bf6862906d86b7c7853427144))
* founding is an operation, so the rite can be run and therefore measured ([ebe3db9](https://github.com/getmilpa/app-runtime/commit/ebe3db990f8cbbff7909940b6bddc7b6a8e9c5ca))

## [0.10.0](https://github.com/getmilpa/app-runtime/compare/v0.9.0...v0.10.0) (2026-08-07)


### Features

* the guard wakes armed, the renewal orients, and the board carries its one write ([0d8ea85](https://github.com/getmilpa/app-runtime/commit/0d8ea852142bfcbc14f5563f0247c655bc3c1e53))

## [0.9.0](https://github.com/getmilpa/app-runtime/compare/v0.8.0...v0.9.0) (2026-08-06)


### Features

* the live Kanban board, the derived capability index, and code that lands through gates ([3520631](https://github.com/getmilpa/app-runtime/commit/3520631f0078951b4bff5c5ce6e69f907a3b67ba))

## [0.8.0](https://github.com/getmilpa/app-runtime/compare/v0.7.0...v0.8.0) (2026-08-05)


### Features

* **agent:** la contención es alcanzable por quien corre el agente, y se declara por clase ([1f8afa4](https://github.com/getmilpa/app-runtime/commit/1f8afa422173dafa2df4b39337cd314c5e08b9fb))

## [0.7.0](https://github.com/getmilpa/app-runtime/compare/v0.6.0...v0.7.0) (2026-08-05)


### Features

* **relay:** el SDK — especialistas en orden fijo, y el artefacto es el bastón ([23ca7a8](https://github.com/getmilpa/app-runtime/commit/23ca7a8f0aaad0f3fb4524883f9ec6bee16206a0))

## [0.6.0](https://github.com/getmilpa/app-runtime/compare/v0.5.0...v0.6.0) (2026-08-05)


### ⚠ BREAKING CHANGES

* un rol declarativo — el prompt sugiere, el resto gobierna

### Features

* un rol declarativo — el prompt sugiere, el resto gobierna ([84a76b0](https://github.com/getmilpa/app-runtime/commit/84a76b089d8b3f27bfd380587bc95f8ef5289dbb))

## [0.5.0](https://github.com/getmilpa/app-runtime/compare/v0.4.1...v0.5.0) (2026-08-05)


### Features

* **channel:** agent_message — el padre corrige a media tarea, y el hijo avisa sin terminar ([932907b](https://github.com/getmilpa/app-runtime/commit/932907b9ffd51c3e49d89bbe793beb38b9116ab6))

## [0.4.1](https://github.com/getmilpa/app-runtime/compare/v0.4.0...v0.4.1) (2026-08-05)


### Bug Fixes

* el reintento del artefacto llegaba sin el trabajo del hijo ([861f860](https://github.com/getmilpa/app-runtime/commit/861f8609b3d0be1faa4a25ac4afef9c04a0ac7a8))

## [0.4.0](https://github.com/getmilpa/app-runtime/compare/v0.3.0...v0.4.0) (2026-08-04)


### ⚠ BREAKING CHANGES

* milpa/agent vuelve a ser opcional — una app tiny volvió a ser tiny

### Bug Fixes

* milpa/agent vuelve a ser opcional — una app tiny volvió a ser tiny ([eb3c0c8](https://github.com/getmilpa/app-runtime/commit/eb3c0c8ebb717715fb24f5455ecb86b2bddd9f48))

## [0.3.0](https://github.com/getmilpa/app-runtime/compare/v0.2.0...v0.3.0) (2026-08-04)


### Features

* las operaciones, el catálogo de capacidades, los tokens y las dos superficies ([9142cc2](https://github.com/getmilpa/app-runtime/commit/9142cc25086e4b0200f8998f954de3f8813a9d31))

## [0.2.0](https://github.com/getmilpa/app-runtime/compare/v0.1.0...v0.2.0) (2026-08-04)


### Features

* el runtime del agente que una app instala, en vez de copiar ([7dc02b1](https://github.com/getmilpa/app-runtime/commit/7dc02b13276f2b99efa3d3ae7d2f63db7216d64b))
