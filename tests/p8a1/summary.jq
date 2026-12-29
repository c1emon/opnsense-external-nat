def ms: (./10000 | round) / 100;
def med: sort | .[1] | ms;
def names: ["check","create","update","capabilities","status","interfaces","observe","inspect","delete"];
def countFor($key): ((.[$key].calls // 0) + (.["afterReply." + $key].calls // 0));
def scenarioKey: [.scenario,.inventory,.batch];
def expected: [
  ([1,2,8][] as $n | ["static",0,$n]),
  ([10,50,100][] as $s | [1,8][] as $n | ["static",$s,$n]),
  ["static",500,8], ["dynamic",0,8], ["mixed",0,8]
] | sort;
group_by(scenarioKey) |
if map(.[0] | scenarioKey) != expected or any(.[];
  map(.mode) != ["plain","plain","plain","trace"] or
  any(.[]; (.operations|keys) != (names|sort)) or
  any(.[]; any(.operations[]; (.elapsedNs|type) != "number" or .elapsedNs < 0)
    or (.operations.create.replyNs|type) != "number" or .operations.create.replyNs < 0
    or .operations.create.replyNs > .operations.create.elapsedNs) or
  .[3].operations.create.stages["lock.callback"].calls == null)
then error("Incomplete matrix") else . end |
(["scenario","stock","batch"] + names + ["createReply","commits","reads","interface","PFread","PFload","rebind"]),
(.[] |
  .[0:3] as $plain | .[3] as $trace |
  [$trace.scenario,$trace.inventory,$trace.batch] +
  [names[] as $key | [$plain[].operations[$key].elapsedNs] | med] +
  [([$plain[].operations.create.replyNs] | med)] +
  ($trace.operations.create.stages | [countFor("sqlite.commit"),countFor("MappingStorage::read"),
    countFor("InterfaceFacts::current"),countFor("StaticAnchor::read"),countFor("StaticAnchor::load"),
    countFor("Reconciliation::rebind")])) | @tsv
