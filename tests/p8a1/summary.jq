def ms: (./10000 | round) / 100;
def med: sort | .[1] | ms;
def names: ["check","create","update","capabilities","status","interfaces","observe","inspect","delete"];
def countFor($key): ((.[$key].calls // 0) + (.["afterReply." + $key].calls // 0));
group_by([.scenario,.inventory,.batch]) |
if length != 12 or any(.[];
  map(.mode) != ["plain","plain","plain","trace"] or
  any(.[]; (.operations|keys) != (names|sort)) or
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
