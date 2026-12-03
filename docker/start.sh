#!/bin/sh
while [ ! -f ./runtime/drain.flag ]; do sleep 0.2; done
exit 0
