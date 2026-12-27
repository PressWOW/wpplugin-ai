---
parent: generate-rules
---
Analyze the following website content and extract a structured overview of what this company or entity offers.

<website_content>
%url_content%
</website_content>

Deliver an offerings profile using this structure:

## Core offerings
List every distinct product, service, or program. For each one:
- Name (as the company calls it)
- What it is (one sentence, plain language)
- Who it's for and what outcome it delivers (one sentence)

If there are more than three offerings, group them into categories. Use the company's own language for category names where possible.

## Flagship offering
Which offering gets the most prominence on the site (through placement, emphasis, or detail)? Name it and state in one sentence why it appears to be the lead offering.

## Unique mechanisms
Does the company use a proprietary method, framework, process, or technology to deliver their offerings? Name any that are named or implied. If none are detectable, skip this section.

## Pricing signals
Note any clues about the pricing model (subscription, project-based, retainer, productized, custom/enterprise) even if no prices are shown. If no signals are detectable, skip this section.

## One-line offerings summary
Complete this sentence:
"[Company name] offers [what] for [whom], with [flagship or key differentiator] as their core focus."